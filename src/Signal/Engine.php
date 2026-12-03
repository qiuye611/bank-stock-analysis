<?php
declare(strict_types=1);

namespace Bank\Signal;

use Bank\Db;
use Bank\Price\Levels;
use Bank\Risk\Sizer;
use Bank\Risk\Tax;
use Bank\Settings;

final class Engine
{
    public function __construct(private Db $db, private Settings $settings)
    {
    }

    public function runLatest(bool $backfillIfEmpty = true): array
    {
        $dates = array_column($this->db->all(
            "SELECT DISTINCT trade_date FROM daily_quotes WHERE ts_code <> 'BK0475' ORDER BY trade_date"
        ), 'trade_date');
        if (!$dates) {
            return ['dates' => 0, 'signals' => 0];
        }
        $existing = (int) $this->db->value('SELECT COUNT(*) FROM signals');
        if ($backfillIfEmpty && $existing === 0) {
            $slice = array_slice($dates, -120);
        } else {
            $slice = [end($dates)];
        }
        $signals = 0;
        foreach ($slice as $date) {
            $signals += $this->runDate((string) $date);
        }
        return ['dates' => count($slice), 'signals' => $signals, 'last' => end($slice)];
    }

    public function runDate(string $date): int
    {
        $params = $this->settings->strategyParams();
        $cost = $this->settings->costParams();
        $sector = $this->db->one('SELECT * FROM sector_status WHERE trade_date = :d', ['d' => $date]);
        $flow = $this->db->one('SELECT * FROM capital_flow WHERE trade_date = :d', ['d' => $date]);
        if (!$flow) {
            $flow = $this->db->one('SELECT * FROM capital_flow WHERE trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['d' => $date]);
        }
        $macroWindow = $this->macroWindow($date);
        $banks = $this->db->all('SELECT ts_code, name FROM stocks WHERE enabled = 1 AND is_index = 0 ORDER BY sort_order');
        $from = date('Y-m-d', strtotime($date . ' -280 days'));
        $bars = $this->db->all(
            'SELECT q.ts_code, q.trade_date, q.open, q.high, q.low, q.close, q.volume,
                    i.ma20, i.ma30, i.ma60, i.ma120, i.rsi14, i.macd_dif, i.macd_dea, i.macd_hist,
                    i.boll_mid, i.boll_upper, i.boll_lower, i.atr20, i.vol_ma5, i.volume_ratio,
                    i.vol_pct_20d, i.weekly_trend, i.rs_slope_20d
             FROM daily_quotes q
             JOIN indicators i ON i.ts_code = q.ts_code AND i.trade_date = q.trade_date
             WHERE q.trade_date BETWEEN :from AND :to AND q.ts_code <> :index
             ORDER BY q.ts_code, q.trade_date',
            ['from' => $from, 'to' => $date, 'index' => 'BK0475']
        );
        $grouped = [];
        foreach ($bars as $bar) {
            $grouped[$bar['ts_code']][] = $bar;
        }
        $count = 0;
        foreach ($banks as $stock) {
            $code = (string) $stock['ts_code'];
            $window = $grouped[$code] ?? [];
            if (!$window || (string) $window[count($window) - 1]['trade_date'] !== $date) {
                continue;
            }
            if ($this->advancePosition($code, $window[count($window) - 1])) {
                $count += $this->evaluateStock($code, (string) $stock['name'], $window, $sector, $flow, $macroWindow, $params, $cost);
            }
        }
        return $count;
    }

    /** @param array<string,mixed> $bar */
    private function advancePosition(string $code, array $bar): bool
    {
        $position = $this->openPosition($code);
        if (!$position) {
            return true;
        }
        $close = (float) $bar['close'];
        $peak = max((float) ($position['peak_price'] ?? 0), $close);
        $this->db->exec('UPDATE positions SET peak_price = :p WHERE id = :id', ['p' => $peak, 'id' => $position['id']]);
        return true;
    }

    /** @param list<array<string,mixed>> $window @param array<string,mixed>|null $sector @param array<string,mixed>|null $flow @param array<string,mixed> $params @param array<string,float> $cost */
    private function evaluateStock(string $code, string $name, array $window, ?array $sector, ?array $flow, bool $macroWindow, array $params, array $cost): int
    {
        $bar = $window[count($window) - 1];
        $date = (string) $bar['trade_date'];
        $close = (float) $bar['close'];
        $position = $this->openPosition($code);
        $lastClosed = $this->db->one(
            'SELECT * FROM positions WHERE ts_code = :c AND status = :s ORDER BY id DESC LIMIT 1',
            ['c' => $code, 's' => 'closed']
        );
        $state = 'flat';
        if ($position) {
            $state = 'long';
        } elseif ($lastClosed && ($lastClosed['exit_reason'] ?? '') === 'stop' && !empty($lastClosed['stopped_until']) && $lastClosed['stopped_until'] >= $date) {
            $state = 'stopped';
        }
        $levels = $this->db->one('SELECT * FROM price_levels WHERE ts_code = :c AND trade_date = :d', ['c' => $code, 'd' => $date]);
        $valuation = $this->db->one('SELECT * FROM valuation WHERE ts_code = :c AND trade_date = :d', ['c' => $code, 'd' => $date]);
        if (!$valuation) {
            $valuation = $this->db->one('SELECT * FROM valuation WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['c' => $code, 'd' => $date]);
        }
        $pb = num_or_null($valuation['pb_pct_5y'] ?? null);
        $ctx = [
            'sector_regime' => $sector['regime'] ?? 'unknown',
            'weekly_trend' => $bar['weekly_trend'] ?? 'unknown',
            'pb_pct' => $pb,
            'north_5d' => num_or_null($flow['north_sum_5d'] ?? null),
            'etf_5d' => num_or_null($flow['bank_etf_sum_5d'] ?? null),
            'macro_window' => $macroWindow,
            'exdiv_window' => $this->exdivWindow($code, $date),
            'in_position' => $state === 'long',
            'entry_price' => $position ? (float) $position['entry_price'] : null,
            'peak_price' => $position ? (float) $position['peak_price'] : null,
            'below_strong_support' => $levels && $close < (float) $levels['strong_support'],
            'above_strong_resistance' => $levels && $close > (float) $levels['strong_resistance'],
        ];
        if ($state === 'stopped') {
            $ctx['in_position'] = false;
        }
        $decision = Gates::evaluate($window, $ctx, $params);
        if ($decision['direction'] === null) {
            $this->annotateCaution($code, $date, $levels, false);
            return 0;
        }
        if ($decision['direction'] === 'buy' && $state === 'long') {
            return 0;
        }
        if ($decision['direction'] === 'buy' && $state === 'stopped') {
            $decision['grade'] = 'observe';
            $decision['downgraded'] = true;
            $decision['annotations'][] = '止损冷却期内，买入保持观察';
        }
        $min = (int) $params['quality_min'];
        if ($decision['direction'] === 'buy' && !$decision['downgraded'] && (int) $decision['score'] < $min) {
            $decision['grade'] = 'observe';
            $decision['annotations'][] = '质量分低于推送门槛';
        }
        if ($decision['direction'] !== null && !$this->cooldownAllows($code, (string) $decision['direction'], $date, $close, (float) ($bar['atr20'] ?? 0), (int) $params['cooldown'], $window)) {
            return 0;
        }

        $stats = $this->rollingStats($code, (float) $params['kelly_p'], (float) $params['kelly_b']);
        $health = $this->db->one(
            'SELECT position_factor, decay_status FROM signal_health WHERE ts_code = :c AND as_of_date <= :d ORDER BY as_of_date DESC, id DESC LIMIT 1',
            ['c' => $code, 'd' => $date]
        );
        $factor = $health ? (float) $health['position_factor'] : 1.0;
        $atr = (float) ($bar['atr20'] ?? 0);
        $atrTarget = $this->atrMedian($code, $atr);
        $entryRef = $state === 'long' && $position ? (float) $position['entry_price'] : $close;
        $sized = Sizer::compute(
            $stats['p'],
            $stats['b'],
            $atrTarget,
            max($atr, 0.0001),
            $pb,
            (float) $params['position_cap'],
            (float) $params['position_floor'],
            $factor,
            $stats['cold']
        );
        $positionPct = $decision['direction'] === 'buy' ? $sized['fraction'] * 100 : null;
        if ($decision['direction'] !== 'buy') {
            $positionPct = null;
        }
        $stop = null;
        $take = null;
        if ($levels && $atr > 0) {
            $rebuilt = Levels::compute(
                (float) $bar['high'],
                (float) $bar['low'],
                $close,
                $atr,
                [],
                [],
                $entryRef,
                $stats['b'],
                (float) $params['atr_stop'],
                (float) $params['k_weak'],
                (float) $params['k_strong']
            );
            $stop = (float) ($levels['stop_loss'] ?? $rebuilt['stop_loss']);
            if ($decision['direction'] === 'buy' || $state === 'long') {
                $stop = min((float) $levels['stop_loss'], $entryRef - (float) $params['atr_stop'] * $atr);
            }
            $take = (float) $levels['take_profit'];
        }
        $divNote = $this->dividendNote($code, $date, $close, $cost, $position);
        $annotations = $decision['annotations'];
        if ($divNote) {
            $annotations[] = $divNote;
        }
        $fund = $this->fundamentalWarning($code, $date, $pb);
        if ($fund) {
            $annotations[] = $fund;
        }
        if ($stats['cold'] && $decision['direction'] === 'buy') {
            $annotations[] = '仓位处于冷启动（默认胜率0.35、盈亏比3.0）';
        }
        if ($health && ($health['decay_status'] ?? '') !== 'normal') {
            $annotations[] = '信号健康状态：' . $health['decay_status'] . '，仓位系数 ' . $factor;
        }
        $existing = $this->db->one(
            'SELECT id, status, narrative FROM signals WHERE ts_code = :c AND trade_date = :d AND direction = :dir',
            ['c' => $code, 'd' => $date, 'dir' => $decision['direction']]
        );
        $grade = (string) $decision['grade'];
        $status = (string) ($existing['status'] ?? 'pending');
        $this->db->upsert('signals', [
            'ts_code' => $code,
            'trade_date' => $date,
            'direction' => $decision['direction'],
            'quality_score' => (int) $decision['score'],
            'grade' => $grade,
            'status' => $status,
            'trigger_price' => round($close, 4),
            'position_pct' => $positionPct !== null ? round($positionPct, 2) : null,
            'stop_price' => $stop !== null ? round($stop, 4) : null,
            'take_profit_price' => $take !== null ? round($take, 4) : null,
            'pb_pct' => $pb,
            'weekly_trend' => $bar['weekly_trend'] ?? null,
            'sector_regime' => $sector['regime'] ?? null,
            'flow_north' => $ctx['north_5d'],
            'flow_etf' => $ctx['etf_5d'],
            'reasons_json' => json_encode($decision['reasons'], JSON_UNESCAPED_UNICODE),
            'levels_json' => $levels ? json_encode($this->levelSnapshot($levels), JSON_UNESCAPED_UNICODE) : null,
            'annotations' => implode('；', array_filter($annotations)),
            'components_json' => json_encode($decision['components'], JSON_UNESCAPED_UNICODE),
            'cold_start' => $stats['cold'] ? 1 : 0,
            'narrative' => $existing['narrative'] ?? null,
            'created_at' => date('Y-m-d H:i:s'),
        ], ['ts_code', 'trade_date', 'direction']);

        if ($existing === null) {
            $saved = $this->db->one(
                'SELECT * FROM signals WHERE ts_code = :c AND trade_date = :d AND direction = :dir',
                ['c' => $code, 'd' => $date, 'dir' => $decision['direction']]
            );
            if ($saved) {
                $this->applyState($saved, $state, $params, $date, $close, $stop);
            }
        }
        $this->annotateCaution($code, $date, $levels, in_array($decision['direction'], ['sell', 'stop'], true));
        return 1;
    }

    /** @param array<string,mixed> $signal @param array<string,mixed> $params */
    private function applyState(array $signal, string $state, array $params, string $date, float $close, ?float $stop): void
    {
        $grade = (string) $signal['grade'];
        $executable = in_array($grade, ['strong', 'executable'], true);
        if ($signal['direction'] === 'buy' && $executable && $state === 'flat') {
            $this->db->exec(
                'INSERT INTO positions (ts_code, status, entry_date, entry_price, weight, stop_price, peak_price, manual)
                 VALUES (:c, :st, :d, :p, :w, :stop, :peak, 0)',
                [
                    'c' => $signal['ts_code'],
                    'st' => 'open',
                    'd' => $date,
                    'p' => $close,
                    'w' => ((float) ($signal['position_pct'] ?? 0)) / 100,
                    'stop' => $stop,
                    'peak' => $close,
                ]
            );
        }
        if (in_array($signal['direction'], ['sell', 'stop'], true) && $executable && $state === 'long') {
            $position = $this->openPosition((string) $signal['ts_code']);
            if (!$position) {
                return;
            }
            $entry = (float) $position['entry_price'];
            $pnl = $entry > 0 ? ($close / $entry - 1) * 100 : 0;
            $hold = $this->holdingDays((string) $position['entry_date'], $date);
            $rate = Tax::rate($hold);
            $until = null;
            if ($signal['direction'] === 'stop') {
                $limit = max(1, (int) $params['cooldown']);
                $dates = array_column($this->db->all(
                    'SELECT trade_date FROM daily_quotes WHERE ts_code = :c AND trade_date > :d ORDER BY trade_date LIMIT ' . $limit,
                    ['c' => $signal['ts_code'], 'd' => $date]
                ), 'trade_date');
                $until = $dates ? (string) end($dates) : date('Y-m-d', strtotime($date . ' +10 days'));
            }
            $this->db->exec(
                'UPDATE positions SET status = :st, exit_date = :d, exit_price = :p, exit_reason = :r, stopped_until = :u WHERE id = :id',
                [
                    'st' => 'closed',
                    'd' => $date,
                    'p' => $close,
                    'r' => $signal['direction'],
                    'u' => $until,
                    'id' => $position['id'],
                ]
            );
            $this->db->exec(
                'INSERT INTO signal_outcomes (signal_id, ts_code, entry_date, entry_price, exit_date, exit_price, hold_days, pnl_pct, stopped, tax_rate, after_tax_pct)
                 VALUES (:sid, :c, :ed, :ep, :xd, :xp, :h, :pnl, :stopped, :tax, :after)',
                [
                    'sid' => $signal['id'],
                    'c' => $signal['ts_code'],
                    'ed' => $position['entry_date'],
                    'ep' => $entry,
                    'xd' => $date,
                    'xp' => $close,
                    'h' => $hold,
                    'pnl' => round($pnl, 4),
                    'stopped' => $signal['direction'] === 'stop' ? 1 : 0,
                    'tax' => $rate,
                    'after' => round($pnl, 4),
                ]
            );
        }
    }

    /** @param list<array<string,mixed>> $window */
    private function cooldownAllows(string $code, string $direction, string $date, float $price, float $atr, int $cooldown, array $window): bool
    {
        $last = $this->db->one(
            'SELECT trade_date, trigger_price FROM signals WHERE ts_code = :c AND direction = :d AND trade_date < :date ORDER BY trade_date DESC LIMIT 1',
            ['c' => $code, 'd' => $direction, 'date' => $date]
        );
        if (!$last) {
            return true;
        }
        $bars = 0;
        foreach ($window as $bar) {
            if ((string) $bar['trade_date'] > (string) $last['trade_date']) {
                $bars++;
            }
        }
        $gap = abs($price - (float) $last['trigger_price']);
        $far = $atr <= 0 || $gap >= 0.5 * $atr;
        return $bars >= $cooldown && $far;
    }

    /** @return array{p:float,b:float,cold:bool} */
    private function rollingStats(string $code, float $defaultP, float $defaultB): array
    {
        $rows = $this->db->all(
            'SELECT pnl_pct FROM signal_outcomes WHERE ts_code = :c ORDER BY exit_date DESC LIMIT 20',
            ['c' => $code]
        );
        if (count($rows) < 20) {
            return ['p' => $defaultP, 'b' => $defaultB, 'cold' => true];
        }
        $wins = [];
        $losses = [];
        foreach ($rows as $row) {
            $pnl = (float) $row['pnl_pct'];
            if ($pnl >= 0) {
                $wins[] = $pnl;
            } else {
                $losses[] = abs($pnl);
            }
        }
        $p = count($wins) / count($rows);
        $avgWin = $wins ? array_sum($wins) / count($wins) : 0.0;
        $avgLoss = $losses ? array_sum($losses) / count($losses) : 0.0;
        $b = $avgLoss > 0 ? $avgWin / $avgLoss : $defaultB;
        return ['p' => $p, 'b' => max($b, 0.1), 'cold' => false];
    }

    private function atrMedian(string $code, float $fallback): float
    {
        $rows = $this->db->all(
            'SELECT atr20 FROM indicators WHERE ts_code = :c AND atr20 IS NOT NULL ORDER BY trade_date',
            ['c' => $code]
        );
        $values = array_map(static fn (array $r): float => (float) $r['atr20'], $rows);
        if (!$values) {
            return $fallback;
        }
        sort($values);
        $mid = (int) floor((count($values) - 1) / 2);
        return $values[$mid] > 0 ? $values[$mid] : $fallback;
    }

    private function openPosition(string $code): ?array
    {
        return $this->db->one(
            'SELECT * FROM positions WHERE ts_code = :c AND status = :s ORDER BY id DESC LIMIT 1',
            ['c' => $code, 's' => 'open']
        );
    }

    private function macroWindow(string $date): bool
    {
        $events = $this->db->all(
            'SELECT event_date, event_type FROM macro_events WHERE event_date BETWEEN :a AND :b',
            ['a' => date('Y-m-d', strtotime($date . ' -10 days')), 'b' => date('Y-m-d', strtotime($date . ' +10 days'))]
        );
        $trading = array_column($this->db->all(
            "SELECT DISTINCT trade_date FROM daily_quotes WHERE trade_date BETWEEN :a AND :b ORDER BY trade_date",
            ['a' => date('Y-m-d', strtotime($date . ' -20 days')), 'b' => date('Y-m-d', strtotime($date . ' +20 days'))]
        ), 'trade_date');
        $pos = array_search($date, $trading, true);
        foreach ($events as $event) {
            $type = (string) $event['event_type'];
            $eventPos = array_search((string) $event['event_date'], $trading, true);
            if ($type === 'lpr') {
                if ($eventPos === false || $pos === false) {
                    if (abs((strtotime($date) - strtotime((string) $event['event_date'])) / 86400) <= 3) {
                        return true;
                    }
                    continue;
                }
                if (abs($pos - $eventPos) <= 1) {
                    return true;
                }
            }
            if (in_array($type, ['regulation', '监管'], true) && (string) $event['event_date'] === $date) {
                return true;
            }
        }
        return false;
    }

    private function exdivWindow(string $code, string $date): bool
    {
        $dates = array_column($this->db->all(
            'SELECT trade_date FROM daily_quotes WHERE ts_code = :c AND trade_date BETWEEN :a AND :b ORDER BY trade_date',
            ['c' => $code, 'a' => date('Y-m-d', strtotime($date . ' -20 days')), 'b' => date('Y-m-d', strtotime($date . ' +20 days'))]
        ), 'trade_date');
        $pos = array_search($date, $dates, true);
        $divs = $this->db->all('SELECT ex_date FROM dividend_calendar WHERE ts_code = :c AND ex_date IS NOT NULL', ['c' => $code]);
        foreach ($divs as $div) {
            $ex = (string) $div['ex_date'];
            $exPos = array_search($ex, $dates, true);
            if ($pos !== false && $exPos !== false && abs($pos - $exPos) <= 3) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,float> $cost @param array<string,mixed>|null $position */
    private function dividendNote(string $code, string $date, float $price, array $cost, ?array $position): ?string
    {
        $next = $this->db->one(
            'SELECT * FROM dividend_calendar WHERE ts_code = :c AND ex_date >= :d ORDER BY ex_date LIMIT 1',
            ['c' => $code, 'd' => date('Y-m-d', strtotime($date . ' -5 days'))]
        );
        if (!$next || empty($next['ex_date'])) {
            return null;
        }
        $days = (int) round((strtotime((string) $next['ex_date']) - strtotime($date)) / 86400);
        $held = $position ? $this->holdingDays((string) $position['entry_date'], $date) : null;
        $note = Tax::holdingNote($days);
        if ($held !== null && $held > 365) {
            $note = '已持有超过1年，分红免税';
        }
        return $note;
    }

    private function fundamentalWarning(string $code, string $date, ?float $pb): ?string
    {
        $funds = $this->db->all(
            'SELECT * FROM fundamentals WHERE ts_code = :c AND report_date <= :d ORDER BY report_date DESC LIMIT 2',
            ['c' => $code, 'd' => $date]
        );
        if (count($funds) < 2 || $pb === null) {
            return null;
        }
        $roeDown = num_or_null($funds[0]['roe']) !== null && num_or_null($funds[1]['roe']) !== null
            && (float) $funds[0]['roe'] < (float) $funds[1]['roe'];
        $nplUp = num_or_null($funds[0]['npl_ratio']) !== null && num_or_null($funds[1]['npl_ratio']) !== null
            && (float) $funds[0]['npl_ratio'] > (float) $funds[1]['npl_ratio'];
        $past = $this->db->one(
            'SELECT pb_pct_5y FROM valuation WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 1 OFFSET 60',
            ['c' => $code, 'd' => $date]
        );
        $pbDown = $past && num_or_null($past['pb_pct_5y']) !== null && $pb < (float) $past['pb_pct_5y'] - 5;
        if ($pbDown && ($roeDown || $nplUp)) {
            return '基本面预警：估值分位下移且ROE下降或不良率上升，建议减仓评估';
        }
        return null;
    }

    private function holdingDays(string $from, string $to): int
    {
        return max(0, (int) round((strtotime($to) - strtotime($from)) / 86400));
    }

    /** @param array<string,mixed> $levels @return array<string,mixed> */
    private function levelSnapshot(array $levels): array
    {
        $keys = ['strong_support', 'weak_support', 'pivot', 'weak_resistance', 'strong_resistance', 'take_profit', 'stop_loss', 'atr20', 'location_tag', 'caution', 'pivot_method'];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $levels[$key] ?? null;
        }
        return $out;
    }

    private function annotateCaution(string $code, string $date, ?array $levels, bool $sellTriggered): void
    {
        if (!$levels) {
            return;
        }
        $closeRow = $this->db->one('SELECT close FROM daily_quotes WHERE ts_code = :c AND trade_date = :d', ['c' => $code, 'd' => $date]);
        if (!$closeRow) {
            return;
        }
        $caution = Levels::caution((float) $closeRow['close'], $levels, $sellTriggered);
        $this->db->exec(
            'UPDATE price_levels SET caution = :c WHERE ts_code = :code AND trade_date = :d',
            ['c' => $caution, 'code' => $code, 'd' => $date]
        );
    }
}
