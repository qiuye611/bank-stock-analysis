<?php
declare(strict_types=1);

namespace Bank\Price;

/**
 * 七级价格带：枢轴点骨架 + ATR 区间 + 近端摆动点替换。
 * 档位是历史波动结构的参考区间，不预测未来。
 */
final class Levels
{
    /**
     * @param list<float> $swingHighs
     * @param list<float> $swingLows
     * @return array<string, float|string|null>
     */
    public static function compute(
        float $prevHigh,
        float $prevLow,
        float $prevClose,
        float $atr,
        array $swingHighs,
        array $swingLows,
        float $entry,
        float $payoffRatio,
        float $atrStopMult = 2.0,
        float $kWeak = 0.3,
        float $kStrong = 0.5
    ): array {
        $pp = ($prevHigh + $prevLow + $prevClose) / 3;
        $r1 = 2 * $pp - $prevLow;
        $s1 = 2 * $pp - $prevHigh;
        $r2 = $pp + ($prevHigh - $prevLow);
        $s2 = $pp - ($prevHigh - $prevLow);

        $method = 'pivot+atr';
        $strongRes = self::replaceWithSwing($r2, $swingHighs, $atr);
        $strongSup = self::replaceWithSwing($s2, $swingLows, $atr);
        if ($strongRes !== $r2 || $strongSup !== $s2) {
            $method = 'pivot+atr+swing';
        }

        $weakRes = $r1;
        $weakSup = $s1;
        $atrSafe = max($atr, 0.0001);

        $structTarget = $strongRes + $atrSafe;
        $rrTarget = $entry + $payoffRatio * $atrStopMult * $atrSafe;
        $above = array_values(array_filter(
            [$structTarget, $rrTarget],
            static fn (float $price): bool => $price > $entry
        ));
        $takeProfit = $above ? min($above) : max($structTarget, $entry);
        $stop = min($strongSup - 0.5 * $atrSafe, $entry - $atrStopMult * $atrSafe);

        $zone = static function (float $value, float $k) use ($atrSafe): array {
            return [$value, $value - $k * $atrSafe, $value + $k * $atrSafe];
        };
        [$ss, $ssL, $ssH] = $zone($strongSup, $kStrong);
        [$ws, $wsL, $wsH] = $zone($weakSup, $kWeak);
        [$pv, $pvL, $pvH] = $zone($pp, $kWeak);
        [$wr, $wrL, $wrH] = $zone($weakRes, $kWeak);
        [$sr, $srL, $srH] = $zone($strongRes, $kStrong);

        return [
            'strong_support' => $ss,
            'strong_support_low' => $ssL,
            'strong_support_high' => $ssH,
            'weak_support' => $ws,
            'weak_support_low' => $wsL,
            'weak_support_high' => $wsH,
            'pivot' => $pv,
            'pivot_low' => $pvL,
            'pivot_high' => $pvH,
            'weak_resistance' => $wr,
            'weak_resistance_low' => $wrL,
            'weak_resistance_high' => $wrH,
            'strong_resistance' => $sr,
            'strong_resistance_low' => $srL,
            'strong_resistance_high' => $srH,
            'take_profit' => $takeProfit,
            'stop_loss' => $stop,
            'atr20' => $atrSafe,
            'pivot_method' => $method,
            'entry_ref' => $entry,
        ];
    }

    /** @param list<float> $highs @param list<float> $lows @return array{0:list<float>,1:list<float>} */
    public static function swings(array $highs, array $lows, int $window = 3): array
    {
        $swingHigh = [];
        $swingLow = [];
        $n = min(count($highs), count($lows));
        for ($i = $window; $i < $n - $window; $i++) {
            $hSlice = array_slice($highs, $i - $window, $window * 2 + 1);
            $lSlice = array_slice($lows, $i - $window, $window * 2 + 1);
            if ($highs[$i] >= max($hSlice)) {
                $swingHigh[] = $highs[$i];
            }
            if ($lows[$i] <= min($lSlice)) {
                $swingLow[] = $lows[$i];
            }
        }
        return [$swingHigh, $swingLow];
    }

    /** @param list<float> $swings */
    public static function replaceWithSwing(float $candidate, array $swings, float $atr): float
    {
        $best = null;
        $bestDist = 0.5 * max($atr, 0.0);
        foreach ($swings as $price) {
            $dist = abs($price - $candidate);
            if ($dist <= 0.5 * max($atr, 0.0) && ($best === null || $dist < $bestDist)) {
                $best = $price;
                $bestDist = $dist;
            }
        }
        return $best ?? $candidate;
    }

    public static function location(float $close, array $levels): string
    {
        $ss = (float) ($levels['strong_support'] ?? 0);
        $ws = (float) ($levels['weak_support'] ?? 0);
        $pv = (float) ($levels['pivot'] ?? 0);
        $wr = (float) ($levels['weak_resistance'] ?? 0);
        $sr = (float) ($levels['strong_resistance'] ?? 0);
        if ($close < $ss) {
            return '强支撑下方';
        }
        if ($close < $ws) {
            return '强支撑与弱支撑之间';
        }
        if ($close < $pv) {
            return '弱支撑与分水岭之间';
        }
        if ($close < $wr) {
            return '分水岭与弱压力之间';
        }
        if ($close < $sr) {
            return '弱压力与强压力之间';
        }
        return '强压力上方';
    }

    public static function caution(float $close, array $levels, bool $sellTriggered): ?string
    {
        $sr = (float) ($levels['strong_resistance'] ?? 0);
        if (!$sellTriggered && $sr > 0 && $close > $sr) {
            return '接近承压区，不建议追高';
        }
        $pv = (float) ($levels['pivot'] ?? 0);
        $wr = (float) ($levels['weak_resistance'] ?? 0);
        if ($close >= $pv && $close < $wr) {
            return '中性';
        }
        return null;
    }
}
