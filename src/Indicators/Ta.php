<?php
declare(strict_types=1);

namespace Bank\Indicators;

/**
 * 纯 PHP 技术指标。公式对齐 TA-Lib：EMA 用 SMA 作种子，BOLL 用总体标准差，RSI/ATR 用 Wilder 平滑。
 * 有 robertgdev/ta-lib-hybrid 时可由调用方替换；日线规模下本实现足够。
 */
final class Ta
{
    /** @param list<array{trade_date:string,close:mixed}> $quotes @return array<string,string> */
    public static function weeklyTrend(array $quotes): array
    {
        $weekCloses = [];
        foreach ($quotes as $row) {
            $weekCloses[date('oW', strtotime($row['trade_date']))] = (float) $row['close'];
        }
        $weekIndices = array_flip(array_keys($weekCloses));
        $closes = array_values($weekCloses);
        $ema12 = self::ema($closes, 12);
        $ema30 = self::ema($closes, 30);
        $seed30 = array_sum(array_slice($closes, 0, 29));
        $trends = [];
        foreach ($quotes as $row) {
            $date = $row['trade_date'];
            $i = $weekIndices[date('oW', strtotime($date))];
            if ($i < 29) {
                $trends[$date] = 'unknown';
                continue;
            }
            $close = (float) $row['close'];
            // Extend the last completed week's EMA with this session's close only.
            $fast = $ema12[$i - 1] + ($close - $ema12[$i - 1]) * (2 / 13);
            $slow = $i === 29 ? ($seed30 + $close) / 30
                : $ema30[$i - 1] + ($close - $ema30[$i - 1]) * (2 / 31);
            $trends[$date] = match ($fast <=> $slow) {
                1 => 'up',
                -1 => 'down',
                default => 'unknown',
            };
        }
        return $trends;
    }

    /** @param list<float|null> $values @return list<float|null> */
    public static function sma(array $values, int $period): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        if ($period <= 0) {
            return $out;
        }
        $sum = 0.0;
        $valid = 0;
        $queue = [];
        foreach ($values as $i => $value) {
            if ($value === null) {
                $queue = [];
                $sum = 0.0;
                $valid = 0;
                continue;
            }
            $queue[] = $value;
            $sum += $value;
            $valid++;
            if ($valid > $period) {
                $sum -= array_shift($queue);
                $valid--;
            }
            if ($valid === $period) {
                $out[$i] = $sum / $period;
            }
        }
        return $out;
    }

    /** @param list<float|null> $values @return list<float|null> */
    public static function ema(array $values, int $period): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        if ($period <= 0) {
            return $out;
        }
        $k = 2 / ($period + 1);
        $seed = [];
        $prev = null;
        foreach ($values as $i => $value) {
            if ($value === null) {
                $seed = [];
                $prev = null;
                continue;
            }
            if ($prev === null) {
                $seed[] = $value;
                if (count($seed) === $period) {
                    $prev = array_sum($seed) / $period;
                    $out[$i] = $prev;
                }
                continue;
            }
            $prev = ($value - $prev) * $k + $prev;
            $out[$i] = $prev;
        }
        return $out;
    }

    /** @param list<float|null> $values @return list<float|null> */
    public static function rsi(array $values, int $period = 14): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        if ($period <= 0 || $n === 0) {
            return $out;
        }
        $gain = 0.0;
        $loss = 0.0;
        $seeded = 0;
        $avgGain = null;
        $avgLoss = null;
        for ($i = 1; $i < $n; $i++) {
            if ($values[$i] === null || $values[$i - 1] === null) {
                $seeded = 0;
                $gain = 0.0;
                $loss = 0.0;
                $avgGain = null;
                $avgLoss = null;
                continue;
            }
            $change = $values[$i] - $values[$i - 1];
            $g = max($change, 0);
            $l = max(-$change, 0);
            if ($avgGain === null) {
                $gain += $g;
                $loss += $l;
                $seeded++;
                if ($seeded === $period) {
                    $avgGain = $gain / $period;
                    $avgLoss = $loss / $period;
                    $out[$i] = self::rsiValue($avgGain, $avgLoss);
                }
                continue;
            }
            $avgGain = ($avgGain * ($period - 1) + $g) / $period;
            $avgLoss = ($avgLoss * ($period - 1) + $l) / $period;
            $out[$i] = self::rsiValue($avgGain, $avgLoss);
        }
        return $out;
    }

    private static function rsiValue(float $avgGain, float $avgLoss): float
    {
        if ($avgLoss == 0.0) {
            return $avgGain == 0.0 ? 50.0 : 100.0;
        }
        $rs = $avgGain / $avgLoss;
        return 100 - (100 / (1 + $rs));
    }

    /**
     * @param list<float|null> $values
     * @return array{dif:list<float|null>,dea:list<float|null>,hist:list<float|null>}
     */
    public static function macd(array $values, int $fast = 12, int $slow = 26, int $signal = 9): array
    {
        $emaFast = self::ema($values, $fast);
        $emaSlow = self::ema($values, $slow);
        $dif = [];
        foreach ($values as $i => $_) {
            $dif[$i] = ($emaFast[$i] === null || $emaSlow[$i] === null) ? null : $emaFast[$i] - $emaSlow[$i];
        }
        $dea = self::ema($dif, $signal);
        $hist = [];
        foreach ($dif as $i => $value) {
            $hist[$i] = ($value === null || $dea[$i] === null) ? null : $value - $dea[$i];
        }
        return ['dif' => $dif, 'dea' => $dea, 'hist' => $hist];
    }

    /**
     * @param list<float|null> $values
     * @return array{mid:list<float|null>,upper:list<float|null>,lower:list<float|null>}
     */
    public static function boll(array $values, int $period = 20, float $mult = 2.0): array
    {
        $n = count($values);
        $mid = self::sma($values, $period);
        $upper = array_fill(0, $n, null);
        $lower = array_fill(0, $n, null);
        for ($i = 0; $i < $n; $i++) {
            if ($mid[$i] === null) {
                continue;
            }
            $slice = array_slice($values, $i - $period + 1, $period);
            if (in_array(null, $slice, true)) {
                continue;
            }
            $mean = $mid[$i];
            $var = 0.0;
            foreach ($slice as $value) {
                $var += ($value - $mean) ** 2;
            }
            $std = sqrt($var / $period);
            $upper[$i] = $mean + $mult * $std;
            $lower[$i] = $mean - $mult * $std;
        }
        return ['mid' => $mid, 'upper' => $upper, 'lower' => $lower];
    }

    /**
     * @param list<float|null> $high
     * @param list<float|null> $low
     * @param list<float|null> $close
     * @return list<float|null>
     */
    public static function atr(array $high, array $low, array $close, int $period = 20): array
    {
        $n = count($close);
        $tr = array_fill(0, $n, null);
        for ($i = 0; $i < $n; $i++) {
            if ($high[$i] === null || $low[$i] === null || $close[$i] === null) {
                continue;
            }
            if ($i === 0 || $close[$i - 1] === null) {
                $tr[$i] = $high[$i] - $low[$i];
                continue;
            }
            $tr[$i] = max($high[$i] - $low[$i], abs($high[$i] - $close[$i - 1]), abs($low[$i] - $close[$i - 1]));
        }
        $out = array_fill(0, $n, null);
        $seed = 0.0;
        $count = 0;
        $prev = null;
        foreach ($tr as $i => $value) {
            if ($value === null) {
                $seed = 0.0;
                $count = 0;
                $prev = null;
                continue;
            }
            if ($prev === null) {
                $seed += $value;
                $count++;
                if ($count === $period) {
                    $prev = $seed / $period;
                    $out[$i] = $prev;
                }
                continue;
            }
            $prev = ($prev * ($period - 1) + $value) / $period;
            $out[$i] = $prev;
        }
        return $out;
    }

    /** @param list<float> $values */
    public static function linregSlope(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $sx = 0.0;
        $sy = 0.0;
        $sxx = 0.0;
        $sxy = 0.0;
        foreach ($values as $i => $y) {
            $x = $i + 1;
            $sx += $x;
            $sy += $y;
            $sxx += $x * $x;
            $sxy += $x * $y;
        }
        $den = $n * $sxx - $sx * $sx;
        if ($den == 0.0) {
            return 0.0;
        }
        return ($n * $sxy - $sx * $sy) / $den;
    }

    /** 当前值在窗口中的分位，0–100。窗口内小于等于当前值的占比。 */
    public static function percentileRank(array $window, float $current): ?float
    {
        $clean = [];
        foreach ($window as $value) {
            if ($value !== null && is_numeric($value)) {
                $clean[] = (float) $value;
            }
        }
        $count = count($clean);
        if ($count === 0) {
            return null;
        }
        $le = 0;
        foreach ($clean as $value) {
            if ($value <= $current) {
                $le++;
            }
        }
        return $le / $count * 100;
    }

    /** @param list<float|null> $values @return list<float|null> */
    public static function stdev(array $values, int $period): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        for ($i = $period - 1; $i < $n; $i++) {
            $slice = array_slice($values, $i - $period + 1, $period);
            if (in_array(null, $slice, true)) {
                continue;
            }
            $mean = array_sum($slice) / $period;
            $var = 0.0;
            foreach ($slice as $value) {
                $var += ($value - $mean) ** 2;
            }
            $out[$i] = sqrt($var / max($period - 1, 1));
        }
        return $out;
    }
}
