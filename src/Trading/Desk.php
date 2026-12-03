<?php
declare(strict_types=1);

namespace Bank\Trading;

use Bank\Db;
use Bank\Settings;
use InvalidArgumentException;

final class Desk
{
    private Ledger $ledger;
    private Setups $setups;

    public function __construct(private Db $db, private Settings $settings)
    {
        $this->ledger = new Ledger($db);
        $this->setups = new Setups($db);
    }

    public function snapshot(string $date, array $codes): array
    {
        $session = $this->setups->session($date);
        $dataReady = $session !== null && (bool) $this->db->value('SELECT 1 FROM daily_execution_quotes WHERE trade_date = ? LIMIT 1', [$session]);
        $book = $this->ledger->book($date);
        $positions = $this->positions($book, $session);
        $plans = $this->db->all(
            'SELECT p.*, s.name FROM trade_plans p JOIN stocks s ON s.ts_code = p.ts_code
             WHERE p.created_at <= ? ORDER BY p.id DESC',
            [$date . ' 23:59:59']
        );
        $events = $this->events($date);
        $symbols = $this->db->all('SELECT ts_code, name FROM stocks WHERE enabled = 1 AND is_index = 0 ORDER BY sort_order');
        $candidateMap = [];
        $selected = array_fill_keys($codes, true);
        foreach ($symbols as $symbol) {
            $code = $symbol['ts_code'];
            if (!$dataReady || !isset($selected[$code])) {
                continue;
            }
            foreach ($this->setups->forStock($code, $session) as $candidate) {
                $candidateMap[$code][$candidate['setup']] = $candidate + $symbol + ['event' => $this->nearestEvent($events, $code)];
            }
        }
        $candidates = [];
        foreach ($codes as $code) {
            array_push($candidates, ...array_values($candidateMap[$code] ?? []));
        }
        $priority = ['confirmed' => 0, 'watch' => 1, 'near' => 2, 'failed' => 3];
        usort($candidates, static fn (array $a, array $b): int =>
            [$priority[$a['state']], $a['distance'], $a['ts_code']] <=> [$priority[$b['state']], $b['distance'], $b['ts_code']]);

        foreach ($plans as &$plan) {
            $code = $plan['ts_code'];
            $plan['event'] = $this->nearestEvent($events, $code);
            $quote = $this->quote($code, $session);
            $minPrice = $this->db->value('SELECT MIN(close) FROM daily_execution_quotes WHERE ts_code = ? AND trade_date BETWEEN ? AND ?',
                [$code, $plan['snapshot_date'], $session ?? $plan['snapshot_date']]);
            $exDiv = $this->db->value('SELECT 1 FROM dividend_calendar WHERE ts_code = ? AND ex_date > ? AND ex_date <= ? LIMIT 1',
                [$code, $plan['snapshot_date'], $session ?? $plan['snapshot_date']]);
            $plan['market_price'] = $quote['close'] ?? null;
            $entries = array_filter($book['history'], static fn (array $fill): bool => $fill['side'] === 'buy' && (int) $fill['plan_id'] === (int) $plan['id']);
            $plan['filled_shares'] = array_sum(array_column($entries, 'shares'));
            $plan['above_price'] = array_filter($entries, static fn (array $fill): bool => (float) $fill['price'] > (float) $plan['entry_high']) !== [];
            $plan['decision'] = match (true) {
                $plan['status'] === 'cancelled' => '已取消',
                !$quote || $quote['trade_date'] !== $session => '待更新行情',
                $exDiv !== null => '除权后请重新核对计划价格',
                $minPrice !== null && (float) $minPrice <= (float) $plan['stop_price'] => '已失效，触及失效价',
                (float) $quote['close'] > (float) $plan['entry_high'] => '已超出计划价',
                $plan['event'] !== null && $plan['event']['blocks'] => '事件临近，暂缓开仓或加仓',
                $this->setups->confirmsPlan($plan, $session, (float) $quote['close']) => '日线已确认，等执行价复核',
                default => '等待计划条件确认',
            };
        }
        unset($plan);
        foreach ($positions as &$position) {
            $position['event'] = $this->nearestEvent($events, $position['ts_code']);
        }
        unset($position);
        return compact('session', 'dataReady', 'positions', 'plans', 'events', 'candidates', 'symbols', 'book');
    }

    public function recordFill(string $code, array $input): void
    {
        $this->ledger->record($code, $input);
    }

    public function savePlan(string $code, array $input): void
    {
        $setup = (string) ($input['setup'] ?? '');
        $session = $this->setups->session(date('Y-m-d'));
        $candidate = null;
        foreach ($session ? $this->setups->forStock($code, $session) : [] as $item) {
            if ($item['setup'] === $setup && $item['state'] !== 'failed') {
                $candidate = $item;
                break;
            }
        }
        if (!$candidate || ($input['snapshot_date'] ?? '') !== $session) {
            throw new InvalidArgumentException('候选行情或条件已更新，请刷新交易清单后重试');
        }
        $equity = $this->amount($input, 'equity', 1, 1_000_000_000);
        $cash = $this->amount($input, 'cash', 0, $equity);
        $risk = $this->amount($input, 'risk_budget', 1, $equity);
        $stockCap = $this->amount($input, 'stock_cap', 0.1, 100) / 100;
        $sectorCap = $this->amount($input, 'sector_cap', 0.1, 100) / 100;
        $targetFirst = $this->amount($input, 'target_first', 0.1, 100) / 100;
        $targetSecond = $this->amount($input, 'target_second', 0.1, 100) / 100;
        if ($targetSecond <= $targetFirst || $candidate['stop'] <= 0 || $candidate['stop'] >= $candidate['low']) {
            throw new InvalidArgumentException('请检查止盈档顺序和失效价');
        }

        $this->db->transaction(function () use ($code, $setup, $session, $candidate, $equity, $cash, $risk, $stockCap, $sectorCap, $targetFirst, $targetSecond): void {
            $this->ledger->lockStock($code);
            if ($this->db->value("SELECT id FROM trade_plans WHERE ts_code = ? AND status = 'tracking'", [$code])) {
                throw new InvalidArgumentException('该股已有跟踪中的计划，请先结束原计划');
            }
            $book = $this->ledger->book(date('Y-m-d'));
            $exposure = [];
            foreach ($book['positions'] as $position) {
                $quote = $this->quote($position['ts_code'], $session);
                if (!$quote) {
                    throw new InvalidArgumentException('组合有持仓缺少未复权行情，请先补齐行情');
                }
                $exposure[$position['ts_code']] = $position['shares'] * (float) $quote['close'];
            }
            $entry = $candidate['high'];
            $stop = $candidate['stop'];
            $cost = $this->settings->costParams();
            $buyPerShare = $entry * (1 + $cost['commission'] + $cost['slippage'] + $cost['impact']);
            $sellPerShare = $stop * (1 - $cost['commission'] - $cost['stamp'] - $cost['slippage'] - $cost['impact']);
            if ($sellPerShare <= 0 || $buyPerShare <= $sellPerShare) {
                throw new InvalidArgumentException('当前费率设置无法用于测算交易计划');
            }
            $shares = (int) floor(max(0, min(
                $risk / ($buyPerShare - $sellPerShare), $cash / $buyPerShare,
                ($stockCap * $equity - ($exposure[$code] ?? 0)) / $entry,
                ($sectorCap * $equity - array_sum($exposure)) / $entry
            )) / 100) * 100;
            if ($shares < 100) {
                throw new InvalidArgumentException('亏损预算、现金或仓位额度不足一手');
            }
            $trial = max(100, (int) floor($shares / 200) * 100);
            $this->db->insertIgnore('trade_plans', [
                'ts_code' => $code, 'setup' => $setup, 'snapshot_date' => $session,
                'entry_low' => $candidate['low'], 'entry_high' => $entry, 'stop_price' => $stop,
                'target_first' => round($entry * (1 + $targetFirst), 2), 'target_second' => round($entry * (1 + $targetSecond), 2),
                'risk_budget' => $shares * ($buyPerShare - $sellPerShare), 'trial_shares' => $trial, 'max_shares' => $shares,
                'criteria' => $candidate['next'], 'status' => 'tracking', 'created_at' => date('Y-m-d H:i:s'),
            ]);
        });
    }

    public function endPlan(int $id): void
    {
        $this->db->exec("UPDATE trade_plans SET status = 'cancelled' WHERE id = ? AND status = 'tracking'", [$id]);
    }

    public function saveReport(string $code, array $input): void
    {
        $this->ledger->lockStock($code);
        $date = (string) ($input['event_date'] ?? '');
        $title = trim((string) ($input['title'] ?? ''));
        $source = trim((string) ($input['source'] ?? ''));
        if (!Ledger::validDate($date) || $title === '' || mb_strlen($title) > 100 || $source === '' || mb_strlen($source) > 180) {
            throw new InvalidArgumentException('请输入财报日期、标题和公告来源');
        }
        $this->db->upsert('trade_report_events', [
            'ts_code' => $code, 'event_date' => $date, 'title' => $title, 'source' => $source,
            'confirmed' => isset($input['confirmed']) ? 1 : 0,
        ], ['ts_code', 'event_date', 'title']);
    }

    private function amount(array $input, string $field, float $min, float $max): float
    {
        $number = num_or_null($input[$field] ?? null);
        if ($number === null || !is_finite($number) || $number < $min || $number > $max) {
            throw new InvalidArgumentException('请检查计划的资金、亏损预算、仓位和止盈参数');
        }
        return $number;
    }

    private function quote(string $code, ?string $date): ?array
    {
        return $date === null ? null : $this->db->one(
            'SELECT trade_date, open, close FROM daily_execution_quotes WHERE ts_code = ? AND trade_date <= ? ORDER BY trade_date DESC LIMIT 1',
            [$code, $date]
        );
    }

    private function positions(array $book, ?string $session): array
    {
        $out = [];
        $cost = $this->settings->costParams();
        $saleRate = $cost['commission'] + $cost['stamp'] + $cost['slippage'] + $cost['impact'];
        foreach ($book['positions'] as $code => $position) {
            $quote = $this->quote($code, $session);
            $planId = max(array_map(static fn (array $lot): int => (int) $lot['plan_id'], $position['lots']));
            $plan = $planId ? $this->db->one('SELECT * FROM trade_plans WHERE id = ?', [$planId]) : null;
            $protection = null;
            $priorProtection = null;
            $target = null;
            $trimShares = 0;
            if ($plan) {
                $entries = array_values(array_filter($book['history'], static fn (array $fill): bool => $fill['side'] === 'buy' && (int) $fill['plan_id'] === $planId));
                [$protection, $priorProtection] = $this->protection($plan, $entries, $session, $saleRate);
                $bought = array_sum(array_column($entries, 'shares'));
                $remaining = array_sum(array_map(static fn (array $lot): int => (int) $lot['plan_id'] === $planId ? $lot['remaining'] : 0, $position['lots']));
                $third = (int) floor($bought / 300) * 100;
                if ($third > 0) {
                    $sold = $bought - $remaining;
                    if ($sold < $third) {
                        $target = (float) $plan['target_first'];
                        $trimShares = $third - $sold;
                    } elseif ($sold < 2 * $third) {
                        $target = (float) $plan['target_second'];
                        $trimShares = 2 * $third - $sold;
                    }
                }
            }
            $firstLot = reset($position['lots']);
            $price = $quote && $quote['trade_date'] >= $firstLot['trade_date'] ? (float) $quote['close'] : null;
            $fresh = $price !== null && $quote['trade_date'] === $session;
            $gap = $fresh && $priorProtection !== null && (float) $quote['open'] < $priorProtection;
            $stopHit = $gap || ($fresh && $protection !== null && $price <= $protection);
            $action = match (true) {
                !$fresh => '持仓报价待更新',
                $stopHit && $position['sellable'] === 0 => '触及保护价，今日可卖 0 股',
                $gap && $price > $protection => '开盘低于保护价，收盘已收回',
                $gap => '开盘已低于保护价，核对可卖与实际报价',
                $stopHit => '触及保护价，复核退出',
                $target !== null && $price >= $target => '到达减仓档，复核可卖数量',
                $protection === null => '待关联交易计划',
                default => '持仓观察',
            };
            $pnl = $price === null ? null : $price * $position['shares'] * (1 - $saleRate) - $position['basis'];
            $out[] = $position + compact('quote', 'protection', 'target', 'trimShares', 'action', 'pnl', 'stopHit');
        }
        usort($out, static fn (array $a, array $b): int => (int) $b['stopHit'] <=> (int) $a['stopHit']);
        return $out;
    }

    /** @return array{float,float} 收盘保护价和当日开盘前可知的保护价 */
    private function protection(array $plan, array $entries, ?string $session, float $saleRate): array
    {
        $stop = $prior = (float) $plan['stop_price'];
        $from = min(array_column($entries, 'trade_date'));
        $rows = $this->db->all(
            'SELECT r.trade_date, r.close, q.close AS adjusted_close, i.atr20 FROM daily_execution_quotes r
             JOIN daily_quotes q ON q.ts_code = r.ts_code AND q.trade_date = r.trade_date
             LEFT JOIN indicators i ON i.ts_code = r.ts_code AND i.trade_date = r.trade_date
             WHERE r.ts_code = ? AND r.trade_date BETWEEN ? AND ? ORDER BY r.trade_date',
            [$plan['ts_code'], $from, $session ?? $from]
        );
        foreach ($entries as $lot) {
            $basis = (float) $lot['price'] + (float) $lot['fees'] / (int) $lot['shares'];
            foreach ($rows as $row) {
                $close = (float) $row['close'];
                if ($row['trade_date'] < $lot['trade_date'] || $close < 1.05 * $basis) {
                    continue;
                }
                $level = $basis / (1 - $saleRate);
                if ($close >= 1.1 * $basis && (float) $row['adjusted_close'] > 0 && (float) $row['atr20'] > 0) {
                    $level = max($level, $close - 1.5 * (float) $row['atr20'] * $close / (float) $row['adjusted_close']);
                }
                $stop = max($stop, $level);
                if ($session !== null && $row['trade_date'] < $session) {
                    $prior = max($prior, $level);
                }
            }
        }
        return [round($stop, 2), round($prior, 2)];
    }

    private function events(string $date): array
    {
        $end = date('Y-m-d', strtotime($date . ' +14 days'));
        $events = $this->db->all(
            "SELECT ts_code, event_date, title, source, confirmed, 'report' AS kind FROM trade_report_events WHERE event_date BETWEEN ? AND ?
             UNION ALL SELECT NULL, event_date, title, source, CASE WHEN actual_value IS NOT NULL AND actual_value <> '' THEN 1 ELSE 0 END, 'lpr'
                 FROM macro_events WHERE event_type = 'lpr' AND event_date BETWEEN ? AND ?
             UNION ALL SELECT ts_code, ex_date, '现金分红除息', source, 1, 'dividend' FROM dividend_calendar WHERE ex_date BETWEEN ? AND ? AND dps > 0
             ORDER BY event_date", [$date, $end, $date, $end, $date, $end]
        );
        $lastSession = (string) $this->db->value('SELECT MAX(trade_date) FROM daily_quotes');
        $sessions = array_fill_keys(array_column($this->db->all(
            'SELECT DISTINCT trade_date FROM daily_quotes WHERE trade_date BETWEEN ? AND ?', [$date, $end]
        ), 'trade_date'), true);
        foreach ($events as &$event) {
            $days = 0;
            for ($d = strtotime($date . ' +1 day'); $d <= strtotime($event['event_date']); $d = strtotime('+1 day', $d)) {
                $day = date('Y-m-d', $d);
                $days += isset($sessions[$day]) || ($day > $lastSession && (int) date('N', $d) <= 5) ? 1 : 0;
            }
            $event['days'] = $days;
            $event['estimated'] = $event['event_date'] > $lastSession;
            $event['blocks'] = $days <= match ($event['kind']) {'report' => 5, 'lpr' => 2, default => 1};
        }
        unset($event);
        return $events;
    }

    private function nearestEvent(array $events, string $code): ?array
    {
        $earliest = null;
        foreach ($events as $event) {
            if ($event['ts_code'] === null || $event['ts_code'] === $code) {
                if ($event['blocks']) {
                    return $event;
                }
                $earliest ??= $event;
            }
        }
        return $earliest;
    }
}
