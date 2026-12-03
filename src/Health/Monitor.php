<?php
declare(strict_types=1);

namespace Bank\Health;

use Bank\Db;
use Bank\Settings;

final class Monitor
{
    public function __construct(private Db $db, private Settings $settings)
    {
    }

    public function refresh(string $date): int
    {
        $baseline = $this->baseline();
        $codes = $this->db->all("SELECT DISTINCT ts_code FROM signal_outcomes");
        $count = 0;
        foreach ($codes as $row) {
            $this->writeHealth((string) $row['ts_code'], $date, $baseline);
            $count++;
        }
        $this->writeHealth('*', $date, $baseline);
        return $count;
    }

    public function portfolio(string $date): array
    {
        $params = $this->settings->strategyParams();
        $open = $this->db->all("SELECT * FROM positions WHERE status = 'open'");
        $day = $this->bookReturn($date, 1);
        $monthStart = date('Y-m-01', strtotime($date));
        $month = $this->compoundSince($monthStart, $date);
        $alert = null;
        if ($day !== null && $day < -1 * (float) $params['day_dd']) {
            $alert = '组合单日回撤 ' . pct($day * 100, 2) . '，超过 ' . pct((float) $params['day_dd'] * 100, 0) . ' 阈值';
        }
        if ($month !== null && $month < -1 * (float) $params['month_dd']) {
            $alert = '组合月度回撤 ' . pct($month * 100, 2) . '，超过 ' . pct((float) $params['month_dd'] * 100, 0) . ' 阈值';
        }
        if ($alert) {
            $this->db->exec(
                'INSERT INTO operation_logs (created_at, category, action, result, detail) VALUES (:t, :c, :a, :r, :d)',
                ['t' => date('Y-m-d H:i:s'), 'c' => 'risk', 'a' => 'portfolio', 'r' => 'warn', 'd' => '预警：' . $alert]
            );
        }
        return [
            'open_count' => count($open),
            'day' => $day,
            'month' => $month,
            'alert' => $alert,
        ];
    }

    private function writeHealth(string $code, string $date, ?float $baseline): void
    {
        $sql = 'SELECT pnl_pct FROM signal_outcomes';
        $params = [];
        if ($code !== '*') {
            $sql .= ' WHERE ts_code = :c';
            $params['c'] = $code;
        }
        $sql .= ' ORDER BY exit_date DESC LIMIT 20';
        $rows = $this->db->all($sql, $params);
        $n = count($rows);
        if ($n === 0) {
            return;
        }
        $wins = [];
        $losses = [];
        $sum = 0.0;
        foreach ($rows as $row) {
            $pnl = (float) $row['pnl_pct'];
            $sum += $pnl;
            if ($pnl >= 0) {
                $wins[] = $pnl;
            } else {
                $losses[] = abs($pnl);
            }
        }
        $winRate = count($wins) / $n;
        $avgWin = $wins ? array_sum($wins) / count($wins) : 0.0;
        $avgLoss = $losses ? array_sum($losses) / count($losses) : 0.0;
        $payoff = $avgLoss > 0 ? $avgWin / $avgLoss : null;
        $expectancy = $sum / $n;
        $status = '正常';
        $factor = 1.0;
        if ($n >= 20 && $baseline !== null && $baseline > 0 && $expectancy < 0.6 * $baseline) {
            $status = '预警';
            $factor = 0.5;
        }
        if ($n >= 20 && $expectancy <= 0) {
            $status = '暂停';
            $factor = 0.0;
        }
        $this->db->upsert('signal_health', [
            'ts_code' => $code,
            'strategy' => 'enhanced',
            'as_of_date' => $date,
            'sample_n' => $n,
            'win_rate' => $winRate,
            'payoff' => $payoff,
            'expectancy' => $expectancy,
            'baseline_expectancy' => $baseline,
            'decay_status' => $status,
            'position_factor' => $factor,
        ], ['ts_code', 'strategy', 'as_of_date']);
    }

    private function baseline(): ?float
    {
        $row = $this->db->one("SELECT metrics_json FROM backtest_results WHERE strategy = 'enhanced' ORDER BY id DESC LIMIT 1");
        if (!$row) {
            return null;
        }
        $metrics = json_decode((string) $row['metrics_json'], true);
        if (!is_array($metrics)) {
            return null;
        }
        return isset($metrics['expectancy']) ? (float) $metrics['expectancy'] : null;
    }

    private function bookReturn(string $date, int $lookback): ?float
    {
        $positions = $this->db->all("SELECT * FROM positions WHERE status = 'open' AND entry_date < :d", ['d' => $date]);
        if (!$positions) {
            return null;
        }
        $weighted = 0.0;
        $weight = 0.0;
        foreach ($positions as $position) {
            $quotes = $this->db->all(
                'SELECT trade_date, close FROM daily_quotes WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 2',
                ['c' => $position['ts_code'], 'd' => $date]
            );
            if (count($quotes) < 2 || (float) $quotes[1]['close'] == 0.0) {
                continue;
            }
            $ret = (float) $quotes[0]['close'] / (float) $quotes[1]['close'] - 1;
            $w = max((float) $position['weight'], 0.01);
            $weighted += $w * $ret;
            $weight += $w;
        }
        if ($weight <= 0) {
            return null;
        }
        return $weighted / $weight;
    }

    private function compoundSince(string $start, string $end): ?float
    {
        $dates = array_column($this->db->all(
            "SELECT DISTINCT trade_date FROM daily_quotes WHERE trade_date BETWEEN :a AND :b AND ts_code <> 'BK0475' ORDER BY trade_date",
            ['a' => $start, 'b' => $end]
        ), 'trade_date');
        if (count($dates) < 2) {
            return null;
        }
        $equity = 1.0;
        $has = false;
        foreach ($dates as $date) {
            $ret = $this->bookReturn((string) $date, 1);
            if ($ret === null) {
                continue;
            }
            $equity *= 1 + $ret;
            $has = true;
        }
        return $has ? $equity - 1 : null;
    }
}
