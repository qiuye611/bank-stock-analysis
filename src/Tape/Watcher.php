<?php
declare(strict_types=1);

namespace Bank\Tape;

use Bank\Data\Http;
use Bank\Db;
use Bank\Indicators\Ta;
use Bank\Universe;

/**
 * 单票盯盘。只记模拟成交，不向券商报单。
 * 分时 MACD 定方向，逐笔大单定跟买或跟卖，可卖仓位有差价则卖出。
 */
final class Watcher
{
    private const LOT = 100;

    public function __construct(private Db $db, private Http $http = new Http())
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function poll(string $code, float $amountMin, float $spreadPct, bool $armed, bool $once): array
    {
        $amountMin = max(100000.0, $amountMin);
        $spreadPct = min(5.0, max(0.05, $spreadPct));
        $stock = $this->db->one('SELECT name FROM stocks WHERE ts_code = :c', ['c' => $code]);
        $name = (string) ($stock['name'] ?? $code);
        $secid = Universe::secid($code);
        $quote = $this->quote($secid);
        $trends = $this->trends($secid);
        $ticks = $this->ticks($secid);
        if ($quote === null) {
            return ['ok' => false, 'error' => '没有取到行情', 'name' => $name, 'code' => $code];
        }
        $tradeDate = $this->tradeDate($trends) ?? date('Y-m-d');
        $macd = $this->macd($code, $trends);
        $large = $this->largePrints($ticks, $amountMin);
        $state = $this->state($code);
        $rolled = $this->roll($state, $tradeDate);
        $actions = [];
        $note = '';
        if ($armed) {
            if ($state['cursor_key'] === '') {
                $state['cursor_key'] = $this->lastKey($ticks, $tradeDate);
                $note = '已从当前这一笔开始盯，不回放今天早盘。';
            } else {
                $actions = array_merge($actions, $this->followNew($state, $ticks, $tradeDate, $amountMin, $macd['bias']));
            }
            $spread = $this->takeSpread($state, $quote['price'], $tradeDate, $spreadPct);
            if ($spread !== null) {
                $actions[] = $spread;
            }
            $state['trade_date'] = $tradeDate;
            $state['updated_at'] = date('Y-m-d H:i:s');
            $this->saveState($code, $state);
        }
        if ($once && $large) {
            $latest = $large[array_key_last($large)];
            $acted = $this->followOne($state, $latest, $tradeDate, $macd['bias'], true);
            if ($acted !== null) {
                $actions[] = $acted;
                $state['trade_date'] = $tradeDate;
                $state['updated_at'] = date('Y-m-d H:i:s');
                $this->saveState($code, $state);
            }
        }
        $fills = $this->db->all(
            'SELECT trade_date, clock, side, shares, price, reason FROM tape_fills WHERE ts_code = :c ORDER BY id DESC LIMIT 12',
            ['c' => $code]
        );
        return [
            'ok' => true,
            'code' => $code,
            'name' => $name,
            'session' => $this->sessionOpen() ? '交易中' : '已收盘',
            'quote' => $quote,
            'macd' => $macd,
            'prints' => array_slice(array_reverse($large), 0, 8),
            'book' => $this->book($state, $quote['price']),
            'fills' => $fills,
            'actions' => $actions,
            'decision' => $this->decision($large, $macd, $state, $quote['price'], $spreadPct),
            'note' => $note,
            'rules' => [
                'amount' => $amountMin,
                'spread' => $spreadPct,
                'lot' => self::LOT,
            ],
            'rolled' => $rolled,
        ];
    }

    /** @param array<string,mixed> $state */
    private function roll(array &$state, string $tradeDate): bool
    {
        if ($state['trade_date'] === '' || $state['trade_date'] >= $tradeDate) {
            return false;
        }
        $state['sellable'] = $state['shares'];
        $state['trade_date'] = $tradeDate;
        return $state['shares'] > 0;
    }

    /**
     * @param list<array<string,mixed>> $ticks
     * @param array<string,mixed> $state
     * @return list<array<string,mixed>>
     */
    private function followNew(array &$state, array $ticks, string $tradeDate, float $amountMin, string $bias): array
    {
        $actions = [];
        foreach ($ticks as $tick) {
            $key = $tradeDate . '|' . $tick['key'];
            if ($state['cursor_key'] !== '' && strcmp($key, (string) $state['cursor_key']) <= 0) {
                continue;
            }
            $state['cursor_key'] = $key;
            if ($tick['amount'] < $amountMin || $tick['side'] === '') {
                continue;
            }
            $fill = $this->followOne($state, $tick, $tradeDate, $bias, false);
            if ($fill !== null) {
                $actions[] = $fill;
            }
        }
        return $actions;
    }

    /**
     * @param array<string,mixed> $state
     * @param array<string,mixed> $tick
     * @return array<string,mixed>|null
     */
    private function followOne(array &$state, array $tick, string $tradeDate, string $bias, bool $manual): ?array
    {
        $wantBuy = $tick['side'] === 'buy' && $bias === 'buy';
        $wantSell = $tick['side'] === 'sell' && $bias === 'sell';
        if (!$wantBuy && !$wantSell) {
            return null;
        }
        $key = $tradeDate . '|' . $tick['key'];
        if ($wantBuy) {
            return $this->fill($state, $tradeDate, (string) $tick['time'], 'buy', self::LOT, (float) $tick['price'], '跟随大单买入', $key);
        }
        $qty = min(self::LOT, (int) $state['sellable']);
        if ($qty < 1) {
            return null;
        }
        return $this->fill($state, $tradeDate, (string) $tick['time'], 'sell', $qty, (float) $tick['price'], '跟随大单卖出', $key);
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>|null
     */
    private function takeSpread(array &$state, float $price, string $tradeDate, float $spreadPct): ?array
    {
        if ($price <= 0 || (int) $state['sellable'] < 1 || (int) $state['shares'] < 1) {
            return null;
        }
        $avg = (float) $state['cost_amount'] / (int) $state['shares'];
        if ($avg <= 0 || $price < $avg * (1 + $spreadPct / 100)) {
            return null;
        }
        $minute = date('H:i');
        return $this->fill(
            $state,
            $tradeDate,
            $minute,
            'sell',
            (int) $state['sellable'],
            $price,
            '差价达到 ' . number_format($spreadPct, 2) . '%，卖出可卖股',
            'spread|' . $tradeDate . '|' . $minute . '|' . number_format($price, 2, '.', '')
        );
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>|null
     */
    private function fill(array &$state, string $tradeDate, string $clock, string $side, int $shares, float $price, string $reason, string $key): ?array
    {
        if ($shares < 1 || $price <= 0) {
            return null;
        }
        if ($this->db->one('SELECT id FROM tape_fills WHERE tick_key = :k', ['k' => $key])) {
            return null;
        }
        if ($side === 'sell') {
            $shares = min($shares, (int) $state['sellable'], (int) $state['shares']);
            if ($shares < 1) {
                return null;
            }
            $avg = (float) $state['cost_amount'] / (int) $state['shares'];
            $state['shares'] -= $shares;
            $state['sellable'] -= $shares;
            $state['cost_amount'] -= $avg * $shares;
            if ((int) $state['shares'] <= 0) {
                $state['shares'] = 0;
                $state['sellable'] = 0;
                $state['cost_amount'] = 0.0;
            }
        } else {
            $state['shares'] += $shares;
            $state['cost_amount'] += $price * $shares;
        }
        $this->db->exec(
            'INSERT INTO tape_fills (ts_code, trade_date, clock, side, shares, price, reason, tick_key)
             VALUES (:c, :d, :clock, :side, :shares, :price, :reason, :key)',
            [
                'c' => $state['ts_code'],
                'd' => $tradeDate,
                'clock' => $clock,
                'side' => $side,
                'shares' => $shares,
                'price' => $price,
                'reason' => $reason,
                'key' => $key,
            ]
        );
        return ['side' => $side, 'shares' => $shares, 'price' => $price, 'reason' => $reason, 'clock' => $clock];
    }

    /** @return array{price:float,pct:float,prev:float,name:string}|null */
    private function quote(string $secid): ?array
    {
        $json = $this->http->getJson(
            'http://push2.eastmoney.com/api/qt/stock/get?secid=' . rawurlencode($secid)
            . '&fields=f43,f57,f58,f59,f60,f169,f170',
            8
        );
        $data = $json['data'] ?? null;
        if (!is_array($data) || !isset($data['f43'])) {
            return null;
        }
        $scale = 10 ** (int) ($data['f59'] ?? 2);
        if ($scale <= 0) {
            $scale = 100;
        }
        return [
            'price' => ((float) $data['f43']) / $scale,
            'prev' => ((float) ($data['f60'] ?? 0)) / $scale,
            'pct' => ((float) ($data['f170'] ?? 0)) / 100,
            'name' => (string) ($data['f58'] ?? ''),
        ];
    }

    /** @return list<string> */
    private function trends(string $secid): array
    {
        $json = $this->http->getJson(
            'http://push2.eastmoney.com/api/qt/stock/trends2/get?secid=' . rawurlencode($secid)
            . '&fields1=f1,f2,f3,f4,f5,f6,f7,f8,f9,f10,f11,f12,f13&fields2=f51,f52,f53,f54,f55,f56,f57,f58&iscr=0&ndays=1',
            8
        );
        $rows = $json['data']['trends'] ?? [];
        return is_array($rows) ? array_values(array_filter($rows, 'is_string')) : [];
    }

    /** @param list<string> $trends */
    private function tradeDate(array $trends): ?string
    {
        if (!$trends) {
            return null;
        }
        $last = (string) $trends[array_key_last($trends)];
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $last, $match)) {
            return $match[1];
        }
        return null;
    }

    /**
     * @param list<string> $trends
     * @return array{dif:?float,dea:?float,hist:?float,bias:string,bias_label:string,source:string}
     */
    private function macd(string $code, array $trends): array
    {
        $closes = [];
        foreach ($trends as $line) {
            $part = explode(',', $line);
            if (isset($part[2]) && is_numeric($part[2])) {
                $closes[] = (float) $part[2];
            }
        }
        $pack = count($closes) >= 35 ? Ta::macd($closes) : null;
        $source = '分时';
        if ($pack === null) {
            $source = '日线';
            $rows = $this->db->all(
                'SELECT close FROM daily_quotes WHERE ts_code = :c ORDER BY trade_date',
                ['c' => $code]
            );
            $closes = array_map(static fn (array $row): float => (float) $row['close'], $rows);
            $pack = Ta::macd($closes);
        }
        $i = count($closes) - 1;
        $dif = $i >= 0 ? ($pack['dif'][$i] ?? null) : null;
        $dea = $i >= 0 ? ($pack['dea'][$i] ?? null) : null;
        $hist = $i >= 0 ? ($pack['hist'][$i] ?? null) : null;
        $bias = 'flat';
        if ($dif !== null && $dea !== null) {
            $bias = $dif > $dea ? 'buy' : ($dif < $dea ? 'sell' : 'flat');
        }
        return [
            'dif' => $dif,
            'dea' => $dea,
            'hist' => $hist,
            'bias' => $bias,
            'bias_label' => match ($bias) {
                'buy' => '偏多，只跟主动买入',
                'sell' => '偏空，只跟主动卖出',
                default => '方向不明，不跟单',
            },
            'bias_short' => match ($bias) {
                'buy' => '偏多',
                'sell' => '偏空',
                default => '不明',
            },
            'source' => $source,
        ];
    }

    /**
     * @return list<array{time:string,price:float,volume:float,amount:float,side:string,key:string}>
     */
    private function ticks(string $secid): array
    {
        $json = $this->http->getJson(
            'http://push2.eastmoney.com/api/qt/stock/details/get?secid=' . rawurlencode($secid)
            . '&fields1=f1,f2,f3,f4&fields2=f51,f52,f53,f54,f55&pos=-400',
            8
        );
        $rows = $json['data']['details'] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $ticks = [];
        foreach ($rows as $line) {
            if (!is_string($line)) {
                continue;
            }
            $part = explode(',', $line);
            if (count($part) < 5 || !is_numeric($part[1]) || !is_numeric($part[2])) {
                continue;
            }
            $side = match ($part[4]) {
                '2' => 'buy',
                '1' => 'sell',
                default => '',
            };
            $price = (float) $part[1];
            $volume = (float) $part[2];
            $ticks[] = [
                'time' => $part[0],
                'price' => $price,
                'volume' => $volume,
                'amount' => $price * $volume * 100,
                'side' => $side,
                'key' => $part[0] . '|' . $part[1] . '|' . $part[2] . '|' . $part[4],
            ];
        }
        return $ticks;
    }

    /**
     * @param list<array{time:string,price:float,volume:float,amount:float,side:string,key:string}> $ticks
     * @return list<array{time:string,price:float,volume:float,amount:float,side:string,side_label:string,key:string}>
     */
    private function largePrints(array $ticks, float $amountMin): array
    {
        $rows = [];
        foreach ($ticks as $tick) {
            if ($tick['amount'] < $amountMin || $tick['side'] === '') {
                continue;
            }
            $tick['side_label'] = $tick['side'] === 'buy' ? '主动买' : '主动卖';
            $rows[] = $tick;
        }
        return $rows;
    }

    /** @param list<array{key:string}> $ticks */
    private function lastKey(array $ticks, string $tradeDate): string
    {
        if (!$ticks) {
            return $tradeDate . '|';
        }
        $last = $ticks[array_key_last($ticks)];
        return $tradeDate . '|' . $last['key'];
    }

    /** @return array{ts_code:string,trade_date:string,cursor_key:string,shares:int,sellable:int,cost_amount:float,updated_at:string} */
    private function state(string $code): array
    {
        $row = $this->db->one('SELECT * FROM tape_state WHERE ts_code = :c', ['c' => $code]);
        return [
            'ts_code' => $code,
            'trade_date' => (string) ($row['trade_date'] ?? ''),
            'cursor_key' => (string) ($row['cursor_key'] ?? ''),
            'shares' => (int) ($row['shares'] ?? 0),
            'sellable' => (int) ($row['sellable'] ?? 0),
            'cost_amount' => (float) ($row['cost_amount'] ?? 0),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /** @param array{ts_code:string,trade_date:string,cursor_key:string,shares:int,sellable:int,cost_amount:float,updated_at:string} $state */
    private function saveState(string $code, array $state): void
    {
        $this->db->upsert('tape_state', [
            'ts_code' => $code,
            'trade_date' => $state['trade_date'],
            'cursor_key' => $state['cursor_key'],
            'shares' => $state['shares'],
            'sellable' => $state['sellable'],
            'cost_amount' => $state['cost_amount'],
            'updated_at' => $state['updated_at'],
        ], ['ts_code']);
    }

    /**
     * @param array{shares:int,sellable:int,cost_amount:float} $state
     * @return array{shares:int,sellable:int,avg:?float,pnl:?float,pnl_pct:?float}
     */
    private function book(array $state, float $price): array
    {
        $shares = (int) $state['shares'];
        $avg = $shares > 0 ? (float) $state['cost_amount'] / $shares : null;
        $pnl = ($avg !== null && $price > 0) ? ($price - $avg) * $shares : null;
        $pnlPct = ($avg !== null && $avg > 0 && $price > 0) ? ($price / $avg - 1) * 100 : null;
        return [
            'shares' => $shares,
            'sellable' => (int) $state['sellable'],
            'avg' => $avg,
            'pnl' => $pnl,
            'pnl_pct' => $pnlPct,
        ];
    }

    /**
     * @param list<array{time:string,price:float,amount:float,side:string,side_label:string}> $large
     * @param array{bias:string,bias_label:string} $macd
     * @param array{sellable:int,shares:int,cost_amount:float} $state
     */
    private function decision(array $large, array $macd, array $state, float $price, float $spreadPct): string
    {
        if ((int) $state['sellable'] > 0 && (int) $state['shares'] > 0 && $price > 0) {
            $avg = (float) $state['cost_amount'] / (int) $state['shares'];
            if ($avg > 0 && $price >= $avg * (1 + $spreadPct / 100)) {
                return '可卖股浮盈已到 ' . number_format($spreadPct, 2) . '%，开启盯盘后卖出 ' . (int) $state['sellable'] . ' 股。';
            }
        }
        if (!$large) {
            return '最近一段逐笔里没有达到金额阈值的大单。';
        }
        $tick = $large[array_key_last($large)];
        $wan = number_format(((float) $tick['amount']) / 10000, 1);
        $head = $tick['time'] . ' ' . $tick['side_label'] . ' ' . $wan . ' 万';
        if ($tick['side'] === 'buy' && $macd['bias'] === 'buy') {
            return $head . '。方向一致，开启后模拟买入 ' . self::LOT . ' 股。当天买入的部分当日不能卖。';
        }
        if ($tick['side'] === 'sell' && $macd['bias'] === 'sell') {
            if ((int) $state['sellable'] < 1) {
                return $head . '。方向一致，但没有可卖股。当天买入要等下一个交易日。';
            }
            return $head . '。方向一致，开启后模拟卖出 ' . min(self::LOT, (int) $state['sellable']) . ' 股。';
        }
        return $head . '。和 MACD 方向不一致，不跟。';
    }

    private function sessionOpen(): bool
    {
        $week = (int) date('N');
        if ($week >= 6) {
            return false;
        }
        $hm = (int) date('Hi');
        return ($hm >= 930 && $hm <= 1130) || ($hm >= 1300 && $hm <= 1500);
    }
}
