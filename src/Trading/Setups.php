<?php
declare(strict_types=1);

namespace Bank\Trading;

use Bank\Backtest\Runner;
use Bank\Db;

final class Setups
{
    public const LABELS = ['pullback' => '趋势回踩', 'breakout' => '缩量整理突破'];
    public const STATES = ['confirmed' => '日线已确认', 'watch' => '等待日线确认', 'near' => '接近条件', 'failed' => '已失效'];

    public function __construct(private Db $db)
    {
    }

    public function session(string $date): ?string
    {
        return $this->db->value('SELECT MAX(trade_date) FROM daily_quotes WHERE trade_date <= ? AND ts_code <> ?', [Runner::completedThrough($date), 'BK0475']);
    }

    public function forStock(string $code, string $session): array
    {
        $rows = $this->db->all(
            'SELECT q.trade_date, q.close, q.high, q.low, q.volume, i.atr20, r.close AS raw_close
             FROM daily_quotes q LEFT JOIN indicators i ON i.ts_code = q.ts_code AND i.trade_date = q.trade_date
             LEFT JOIN daily_execution_quotes r ON r.ts_code = q.ts_code AND r.trade_date = q.trade_date
             WHERE q.ts_code = ? AND q.trade_date BETWEEN ? AND ? AND q.volume > 0 ORDER BY q.trade_date',
            [$code, date('Y-m-d', strtotime($session . ' -260 days')), $session]
        );
        $last = end($rows);
        if (!$last || $last['trade_date'] !== $session || count($rows) < 25 || min((float) $last['close'], (float) $last['raw_close'], (float) $last['atr20']) <= 0) {
            return [];
        }
        $weekCloses = [];
        $week = date('oW', strtotime($session));
        $completedWeek = date('N', strtotime($session)) === '5';
        foreach ($rows as $row) {
            $rowWeek = date('oW', strtotime($row['trade_date']));
            if ($rowWeek < $week || $completedWeek) {
                $weekCloses[$rowWeek] = (float) $row['close'];
            }
        }
        if (count($weekCloses) < 23) {
            return [];
        }
        $weeks = array_values($weekCloses);
        $support = array_sum(array_slice($weeks, -20)) / 20;
        $weekUp = end($weeks) >= $support && $support >= array_sum(array_slice($weeks, -23, 20)) / 20;
        $close = (float) $last['close'];
        $atr = (float) $last['atr20'];
        $prior20 = array_slice($rows, -21, 20);
        $avgVolume = array_sum(array_column($prior20, 'volume')) / 20;
        $volumeRatio = (float) $last['volume'] / $avgVolume;
        $previousClose = (float) $rows[count($rows) - 2]['close'];
        $scale = (float) $last['raw_close'] / $close;
        $result = [];

        $distance = ($close - $support) / $atr;
        $retested = array_filter(array_slice($rows, -3), static fn (array $bar): bool =>
            $bar['low'] <= $support + 0.5 * $atr && $bar['high'] >= $support - 0.5 * $atr) !== [];
        if ($weekUp && ($retested || abs($distance) <= 1.5)) {
            $state = match (true) {
                $distance < -0.75 => 'failed',
                $retested && $close >= $support && $close > $previousClose && $volumeRatio >= 1 => 'confirmed',
                $retested => 'watch',
                default => 'near',
            };
            $result[] = [
                'setup' => 'pullback', 'state' => $state, 'distance' => abs($distance), 'reference' => round($support * $scale, 2),
                'low' => round($support * $scale, 2), 'high' => round(($support + 0.75 * $atr) * $scale, 2),
                'stop' => round(($support - 0.75 * $atr) * $scale, 2),
                'reason' => '已完成周线沿 20 周均线向上' . ($retested ? '，近 3 日回踩支撑' : '，接近支撑'),
                'next' => '日线收于支撑上方且较前收上涨，成交量达到前 20 日日均量',
            ];
        }

        $box = array_slice($rows, -11, 10);
        $ceiling = (float) max(array_column($box, 'high'));
        $floor = (float) min(array_column($box, 'low'));
        $contracted = array_sum(array_column(array_slice($box, -5), 'volume')) / 5 <= 0.85 * $avgVolume;
        $distance = ($close - $ceiling) / $atr;
        if ($weekUp && $contracted && $ceiling - $floor <= 3.5 * $atr && ($distance >= -1.5 || $close < $floor)) {
            $state = match (true) {
                $close < $floor => 'failed',
                $close > $ceiling && $volumeRatio >= 1.2 => 'confirmed',
                $distance >= -0.5 => 'watch',
                default => 'near',
            };
            $result[] = [
                'setup' => 'breakout', 'state' => $state, 'distance' => abs($distance), 'reference' => round($ceiling * $scale, 2),
                'low' => round($ceiling * $scale, 2), 'high' => round(($ceiling + 0.75 * $atr) * $scale, 2),
                'stop' => round(max($floor, $ceiling - $atr) * $scale, 2),
                'reason' => '已完成周线向上，前 10 日整理且前 5 日均量收缩',
                'next' => '日线收盘突破整理上沿，成交量达到前 20 日日均量的 1.2 倍',
            ];
        }

        return array_map(static fn (array $row): array => $row + ['session' => $session, 'close' => (float) $last['raw_close']], $result);
    }

    public function confirmsPlan(array $plan, string $session, float $price): bool
    {
        $bars = $this->db->all('SELECT volume, close FROM daily_quotes WHERE ts_code = ? AND trade_date <= ? AND volume > 0 ORDER BY trade_date DESC LIMIT 21',
            [$plan['ts_code'], $session]);
        if (count($bars) < 21) {
            return false;
        }
        $average = array_sum(array_column(array_slice($bars, 1), 'volume')) / 20;
        $reference = (float) $plan['entry_low'];
        return $plan['setup'] === 'breakout'
            ? $price > $reference && (float) $bars[0]['volume'] >= 1.2 * $average
            : $price >= $reference && (float) $bars[0]['close'] > (float) $bars[1]['close'] && (float) $bars[0]['volume'] >= $average;
    }
}
