<?php
declare(strict_types=1);

namespace Bank\Trading;

use Bank\Db;
use InvalidArgumentException;

final class Ledger
{
    public function __construct(private Db $db)
    {
    }

    public static function validDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    public function record(string $code, array $input): void
    {
        $date = (string) ($input['trade_date'] ?? '');
        $side = (string) ($input['side'] ?? '');
        $shares = filter_var($input['shares'] ?? null, FILTER_VALIDATE_INT);
        $price = num_or_null($input['price'] ?? null);
        $fees = num_or_null($input['fees'] ?? null);
        $planId = (int) ($input['plan_id'] ?? 0);
        $key = (string) ($input['request_key'] ?? '');
        if (!self::validDate($date) || $date > date('Y-m-d') || date('N', strtotime($date)) > 5) {
            throw new InvalidArgumentException('请输入实际成交的交易日期');
        }
        if (!in_array($side, ['buy', 'sell'], true) || !$shares || $shares < 1 || $shares > 100_000_000
            || $price === null || !is_finite($price) || $price < 0.01 || $price > 100_000
            || $fees === null || !is_finite($fees) || $fees < 0 || $fees >= $price * $shares
            || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new InvalidArgumentException('请检查成交方向、股数、价格和费用');
        }
        if ($side === 'buy' && $shares % 100 !== 0) {
            throw new InvalidArgumentException('银行主板买入须按 100 股录入');
        }

        $this->db->transaction(function () use ($code, $date, $side, $shares, $price, $fees, $planId, $key, $input): void {
            $this->lockStock($code);
            if ($this->db->value('SELECT id FROM trade_fills WHERE request_key = ?', [$key])) {
                return;
            }
            $latest = $this->db->value('SELECT MAX(trade_date) FROM trade_fills WHERE ts_code = ?', [$code]);
            if ($latest && $date < $latest) {
                throw new InvalidArgumentException('请按交易日期顺序录入同一只股票的成交');
            }
            $lastMarketDay = $this->db->value('SELECT MAX(trade_date) FROM daily_quotes');
            if ($lastMarketDay && $date <= $lastMarketDay
                && !$this->db->value('SELECT 1 FROM daily_quotes WHERE trade_date = ? LIMIT 1', [$date])) {
                throw new InvalidArgumentException('该日期在本地交易日历中没有交易');
            }
            $book = $this->book($date, $code);
            if ($side === 'sell' && $shares > ($book['positions'][$code]['sellable'] ?? 0)) {
                throw new InvalidArgumentException('卖出超过当日可卖股数，请检查库存和 T+1');
            }
            if ($planId && !$this->db->value('SELECT id FROM trade_plans WHERE id = ? AND ts_code = ?', [$planId, $code])) {
                throw new InvalidArgumentException('成交与交易计划的股票不一致');
            }
            $this->db->insertIgnore('trade_fills', [
                'ts_code' => $code, 'trade_date' => $date, 'side' => $side, 'shares' => $shares, 'price' => $price,
                'fees' => $fees, 'plan_id' => $planId ?: null, 'note' => mb_substr(trim((string) ($input['note'] ?? '')), 0, 200),
                'request_key' => $key,
            ]);
        });
    }

    public function lockStock(string $code): void
    {
        $lock = $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '';
        if (!$this->db->value('SELECT ts_code FROM stocks WHERE ts_code = ? AND is_index = 0' . $lock, [$code])) {
            throw new InvalidArgumentException('请选择银行股');
        }
    }

    public function book(string $date, ?string $code = null): array
    {
        $sql = 'SELECT f.*, s.name FROM trade_fills f JOIN stocks s ON s.ts_code = f.ts_code WHERE f.trade_date <= ?';
        $params = [$date];
        if ($code !== null) {
            $sql .= ' AND f.ts_code = ?';
            $params[] = $code;
        }
        $fills = $this->db->rows($sql . ' ORDER BY f.trade_date, f.id', $params);
        $lots = [];
        $history = [];
        $realized = [];
        foreach ($fills as $fill) {
            $symbol = $fill['ts_code'];
            $shares = (int) $fill['shares'];
            $fill['pnl'] = null;
            if ($fill['side'] === 'buy') {
                $lots[$symbol][$fill['id']] = $fill + ['remaining' => $shares, 'unit_cost' => (float) $fill['price'] + (float) $fill['fees'] / $shares];
            } else {
                $basis = 0.0;
                foreach ($lots[$symbol] ?? [] as $id => $lot) {
                    if ($lot['trade_date'] >= $fill['trade_date'] || $shares === 0) {
                        break;
                    }
                    $used = min($shares, $lot['remaining']);
                    $shares -= $used;
                    $basis += $used * $lot['unit_cost'];
                    if ($used === $lot['remaining']) {
                        unset($lots[$symbol][$id]);
                    } else {
                        $lots[$symbol][$id]['remaining'] -= $used;
                    }
                }
                $fill['pnl'] = (int) $fill['shares'] * (float) $fill['price'] - (float) $fill['fees'] - $basis;
                $realized[$symbol] = ($realized[$symbol] ?? 0.0) + $fill['pnl'];
            }
            $history[$fill['id']] = $fill;
        }

        $positions = [];
        foreach ($lots as $symbol => $open) {
            if (!$open) {
                continue;
            }
            $shares = $sellable = 0;
            $basis = 0.0;
            foreach ($open as $lot) {
                $shares += $lot['remaining'];
                $sellable += $lot['trade_date'] < $date ? $lot['remaining'] : 0;
                $basis += $lot['remaining'] * $lot['unit_cost'];
            }
            $positions[$symbol] = [
                'ts_code' => $symbol, 'name' => reset($open)['name'], 'shares' => $shares, 'sellable' => $sellable,
                'basis' => $basis, 'average' => $basis / $shares, 'lots' => $open, 'realized' => $realized[$symbol] ?? 0.0,
            ];
        }
        return ['positions' => $positions, 'history' => array_values(array_reverse($history)), 'realized' => array_sum($realized)];
    }
}
