<?php
declare(strict_types=1);

namespace Bank\Signal;

/**
 * 七道门控。数值全部由本地规则计算，不依赖外部模型。
 */
final class Gates
{
    /**
     * @param list<array<string,mixed>> $window 按日期升序，最后一根是当日
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function evaluate(array $window, array $ctx, array $params): array
    {
        $empty = self::blank();
        if (count($window) < 5) {
            return $empty;
        }
        $bar = $window[count($window) - 1];
        $techParams = $params;
        $techParams['_sector'] = (string) ($ctx['sector_regime'] ?? 'unknown');
        $techParams['_in_position'] = !empty($ctx['in_position']);
        $techParams['_entry'] = (float) ($ctx['entry_price'] ?? 0);
        $techParams['_peak'] = (float) ($ctx['peak_price'] ?? ($ctx['entry_price'] ?? 0));
        $technical = self::technical($window, $techParams);
        $direction = null;
        $reasons = [];
        if (!empty($ctx['in_position']) && $technical['stop']) {
            $direction = 'stop';
            $reasons = $technical['stop_reasons'];
        } elseif ($technical['sell']) {
            $direction = 'sell';
            $reasons = $technical['sell_reasons'];
        } elseif ($technical['buy']) {
            $direction = 'buy';
            $reasons = $technical['buy_reasons'];
        }
        if ($direction === null) {
            return $empty;
        }

        $annotations = [];
        $downgrade = false;
        $score = 1;
        $components = ['sector' => false, 'weekly' => false, 'daily' => true, 'value' => false, 'level_penalty' => false];

        if ($direction === 'buy') {
            $volPct = $bar['vol_pct_20d'] ?? null;
            if ($volPct !== null && (float) $volPct > (float) $params['vol_high']) {
                return $empty;
            }
            if ($volPct !== null && (float) $volPct < (float) $params['vol_low'] && !self::lowVolSync($bar, $params)) {
                return $empty;
            }
            $pb = $ctx['pb_pct'] ?? null;
            if ($pb !== null && (float) $pb >= (float) $params['pb_block']) {
                return $empty;
            }
            if ($pb === null) {
                $downgrade = true;
                $annotations[] = '估值分位缺失，降为观察';
            } elseif ((float) $pb < (float) $params['pb_bonus']) {
                $score++;
                $components['value'] = true;
                $reasons[] = 'PB近5年分位' . number_format((float) $pb, 1) . '%，处于低估区间';
            }
            $regime = (string) ($ctx['sector_regime'] ?? 'unknown');
            if ($regime === 'headwind') {
                $downgrade = true;
                $annotations[] = '板块逆风，买入降为观察';
            } elseif ($regime === 'tailwind') {
                $score++;
                $components['sector'] = true;
                $reasons[] = '板块处于MA120上方且MA60斜率向上';
            }
            $weekly = (string) ($ctx['weekly_trend'] ?? ($bar['weekly_trend'] ?? 'unknown'));
            if ($weekly === 'down') {
                $downgrade = true;
                $annotations[] = '周线趋势向下，买入降为观察';
            } elseif ($weekly === 'up') {
                $score++;
                $components['weekly'] = true;
                $reasons[] = '周线EMA12高于EMA30';
            }
            $north = $ctx['north_5d'] ?? null;
            $etf = $ctx['etf_5d'] ?? null;
            if ($north !== null && $etf !== null && (float) $north < 0 && (float) $etf < 0) {
                $downgrade = true;
                $annotations[] = '北向与银行ETF 5日净流入均为负，降为观察';
            }
            if (!empty($ctx['macro_window'])) {
                $downgrade = true;
                $annotations[] = '处于宏观事件窗口，降为观察';
            }
            if (!empty($ctx['exdiv_window'])) {
                $downgrade = true;
                $annotations[] = '除权前后3个交易日，买入降为观察';
            }
            if (!empty($ctx['below_strong_support'])) {
                $score--;
                $components['level_penalty'] = true;
                $annotations[] = '收盘价低于强支撑，质量分降1';
            }
        } else {
            $regime = (string) ($ctx['sector_regime'] ?? 'unknown');
            $weekly = (string) ($ctx['weekly_trend'] ?? 'unknown');
            if ($regime === 'headwind') {
                $score++;
                $components['sector'] = true;
            }
            if ($weekly === 'down') {
                $score++;
                $components['weekly'] = true;
            }
        }

        if (!empty($ctx['above_strong_resistance']) && $direction !== 'sell' && $direction !== 'stop') {
            $annotations[] = '接近承压区，不建议追高';
        }
        if ($direction === 'stop' || ($direction === 'sell' && !empty($ctx['in_position']))) {
            $score = max($score, 2);
        }

        if ($score <= 0) {
            return $empty;
        }
        $grade = self::grade($score);
        if ($downgrade) {
            $grade = 'observe';
        }
        return [
            'direction' => $direction,
            'score' => $score,
            'grade' => $grade,
            'reasons' => $reasons,
            'components' => $components,
            'annotations' => $annotations,
            'downgraded' => $downgrade,
        ];
    }

    /** @param list<float> $closes */
    public static function breakoutHolds(array $closes, float $level, float $minPct = 0.03): bool
    {
        $n = count($closes);
        if ($n === 0 || $level <= 0) {
            return false;
        }
        $last = $closes[$n - 1];
        if ($last >= $level * (1 + $minPct)) {
            return true;
        }
        if ($n >= 3 && $closes[$n - 1] > $level && $closes[$n - 2] > $level && $closes[$n - 3] > $level) {
            return true;
        }
        return false;
    }

    /**
     * @param list<array<string,mixed>> $window
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function technical(array $window, array $params): array
    {
        $bar = $window[count($window) - 1];
        $prev = $window[count($window) - 2];
        $close = (float) $bar['close'];
        $maTrend = self::ma($bar, (int) $params['ma_trend']);
        $maPull = self::ma($bar, (int) $params['ma_pullback']);
        $maMid = self::ma($bar, (int) $params['ma_mid']);
        $bollLower = num_or_null($bar['boll_lower'] ?? null);
        $bollUpper = num_or_null($bar['boll_upper'] ?? null);
        $rsi = num_or_null($bar['rsi14'] ?? null);
        $band = (float) $params['pullback_band'];
        $buyChecks = [
            'ma120' => $maTrend !== null && $close > $maTrend,
            'pullback' => self::near($close, $maPull, $band) || self::near($close, $bollLower, $band),
            'macd' => self::goldenCross($prev, $bar) || self::bullishDivergence($window),
            'rsi' => self::rsiRebound($window, (float) $params['rsi_low']),
            'volume' => (float) ($bar['volume_ratio'] ?? 0) >= (float) $params['volume_boost'],
        ];
        $sectorOk = (string) ($params['_sector'] ?? 'pass') !== 'headwind';
        $buy = $buyChecks['pullback'] && $buyChecks['macd'] && $buyChecks['rsi'] && $buyChecks['volume']
            && ($sectorOk ? $buyChecks['ma120'] : true);

        $sellReasons = [];
        if ($bollUpper !== null && $rsi !== null && ($close >= $bollUpper * (1 - $band)) && $rsi > (float) $params['rsi_high']) {
            $sellReasons[] = '收盘触及布林带上轨且RSI>' . $params['rsi_high'];
        }
        if (self::bearishDivergence($window)) {
            $sellReasons[] = '日线MACD顶背离';
        }
        if (self::stallOrShadow($window, (float) $params['volume_boost'])) {
            $sellReasons[] = '放量滞涨或高位长上影';
        }
        if (self::lostMa($window, (int) $params['ma_mid'])) {
            $sellReasons[] = '收盘跌破MA' . $params['ma_mid'] . '且连续3日未收回';
        }

        $stopReasons = [];
        if (!empty($params['_in_position'])) {
            $entry = (float) ($params['_entry'] ?? 0);
            $peak = (float) ($params['_peak'] ?? $entry);
            $atr = (float) ($bar['atr20'] ?? 0);
            if ($entry > 0 && $atr > 0 && $close <= $entry - (float) $params['atr_stop'] * $atr) {
                $stopReasons[] = '收盘触及入场价-' . $params['atr_stop'] . '×ATR20';
            }
            if ($peak > 0 && $close <= $peak * (1 - (float) $params['trail_dd'])) {
                $stopReasons[] = '自持仓高点回撤达到' . number_format((float) $params['trail_dd'] * 100, 0) . '%';
            }
            if (self::lostMa($window, (int) $params['ma_mid'])) {
                $stopReasons[] = '跌破MA' . $params['ma_mid'] . '且3日未收回';
            }
        }

        $buyReasons = [];
        if ($buy) {
            if ($buyChecks['ma120']) {
                $buyReasons[] = '收盘价在MA' . $params['ma_trend'] . '上方';
            }
            if ($buyChecks['pullback']) {
                $buyReasons[] = '价格回踩MA' . $params['ma_pullback'] . '或布林下轨附近';
            }
            if (self::goldenCross($prev, $bar)) {
                $buyReasons[] = 'MACD金叉';
            } elseif (self::bullishDivergence($window)) {
                $buyReasons[] = 'MACD底背离';
            }
            if ($buyChecks['rsi']) {
                $buyReasons[] = 'RSI自' . $params['rsi_low'] . '下方回升';
            }
            $buyReasons[] = '成交量较5日均量放大至' . number_format((float) $bar['volume_ratio'], 2) . '倍';
        }

        return [
            'buy' => $buy,
            'sell' => $sellReasons !== [],
            'stop' => $stopReasons !== [],
            'buy_reasons' => $buyReasons,
            'sell_reasons' => $sellReasons,
            'stop_reasons' => $stopReasons,
            'buy_checks' => $buyChecks,
        ];
    }

    /** @param array<string,mixed> $bar */
    private static function lowVolSync(array $bar, array $params): bool
    {
        $close = (float) $bar['close'];
        $ma = self::ma($bar, (int) $params['ma_mid']);
        $lower = num_or_null($bar['boll_lower'] ?? null);
        $dif = num_or_null($bar['macd_dif'] ?? null);
        $dea = num_or_null($bar['macd_dea'] ?? null);
        return $ma !== null && $close > $ma
            && $lower !== null && $close > $lower
            && $dif !== null && $dea !== null && $dif > $dea;
    }

    /** @param array<string,mixed> $bar */
    private static function ma(array $bar, int $period): ?float
    {
        $key = 'ma' . $period;
        if (!array_key_exists($key, $bar)) {
            return null;
        }
        return num_or_null($bar[$key]);
    }

    private static function near(float $close, ?float $level, float $band): bool
    {
        if ($level === null || $level <= 0) {
            return false;
        }
        return abs($close - $level) / $level <= $band;
    }

    /** @param array<string,mixed> $prev @param array<string,mixed> $bar */
    private static function goldenCross(array $prev, array $bar): bool
    {
        $d0 = num_or_null($prev['macd_dif'] ?? null);
        $e0 = num_or_null($prev['macd_dea'] ?? null);
        $d1 = num_or_null($bar['macd_dif'] ?? null);
        $e1 = num_or_null($bar['macd_dea'] ?? null);
        return $d0 !== null && $e0 !== null && $d1 !== null && $e1 !== null && $d0 <= $e0 && $d1 > $e1;
    }

    /** @param list<array<string,mixed>> $window */
    private static function rsiRebound(array $window, float $threshold): bool
    {
        $n = count($window);
        $today = num_or_null($window[$n - 1]['rsi14'] ?? null);
        $yest = num_or_null($window[$n - 2]['rsi14'] ?? null);
        if ($today === null || $yest === null || $today <= $threshold || $today <= $yest) {
            return false;
        }
        $start = max(0, $n - 6);
        for ($i = $start; $i < $n - 1; $i++) {
            $rsi = num_or_null($window[$i]['rsi14'] ?? null);
            if ($rsi !== null && $rsi < $threshold) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array<string,mixed>> $window */
    private static function bullishDivergence(array $window): bool
    {
        return self::divergence($window, false);
    }

    /** @param list<array<string,mixed>> $window */
    private static function bearishDivergence(array $window): bool
    {
        return self::divergence($window, true);
    }

    /** @param list<array<string,mixed>> $window */
    private static function divergence(array $window, bool $bearish): bool
    {
        $n = count($window);
        if ($n < 15) {
            return false;
        }
        $start = max(2, $n - 28);
        $points = [];
        for ($i = $start; $i < $n - 2; $i++) {
            $c0 = (float) $window[$i - 1]['close'];
            $c1 = (float) $window[$i]['close'];
            $c2 = (float) $window[$i + 1]['close'];
            $isSwing = $bearish ? ($c1 >= $c0 && $c1 >= $c2) : ($c1 <= $c0 && $c1 <= $c2);
            if (!$isSwing) {
                continue;
            }
            $hist = num_or_null($window[$i]['macd_hist'] ?? null);
            if ($hist === null) {
                continue;
            }
            $points[] = ['close' => $c1, 'hist' => $hist];
        }
        if (count($points) < 2) {
            return false;
        }
        $a = $points[count($points) - 2];
        $b = $points[count($points) - 1];
        if ($bearish) {
            return $b['close'] > $a['close'] && $b['hist'] < $a['hist'];
        }
        return $b['close'] < $a['close'] && $b['hist'] > $a['hist'];
    }

    /** @param list<array<string,mixed>> $window */
    private static function stallOrShadow(array $window, float $volumeBoost): bool
    {
        $bar = $window[count($window) - 1];
        $high = (float) $bar['high'];
        $low = (float) $bar['low'];
        $open = (float) $bar['open'];
        $close = (float) $bar['close'];
        $range = $high - $low;
        if ($range <= 0) {
            return false;
        }
        $upper = $high - max($open, $close);
        $ratio = (float) ($bar['volume_ratio'] ?? 0);
        $look = array_slice($window, -20);
        $hh = max(array_map(static fn (array $row): float => (float) $row['high'], $look));
        $nearHigh = $hh > 0 && $close >= $hh * 0.98;
        $longShadow = $upper / $range >= 0.5 && $nearHigh && $ratio >= $volumeBoost;
        $prevClose = (float) $window[count($window) - 2]['close'];
        $chg = $prevClose > 0 ? abs($close / $prevClose - 1) : 1;
        $stall = $nearHigh && $ratio >= $volumeBoost && $chg < 0.003;
        return $longShadow || $stall;
    }

    /** @param list<array<string,mixed>> $window */
    private static function lostMa(array $window, int $period): bool
    {
        if (count($window) < 3) {
            return false;
        }
        $slice = array_slice($window, -3);
        foreach ($slice as $bar) {
            $ma = self::ma($bar, $period);
            if ($ma === null || (float) $bar['close'] >= $ma) {
                return false;
            }
        }
        return true;
    }

    private static function grade(int $score): string
    {
        if ($score >= 3) {
            return 'strong';
        }
        if ($score >= 2) {
            return 'executable';
        }
        return 'observe';
    }

    /** @return array<string,mixed> */
    private static function blank(): array
    {
        return [
            'direction' => null,
            'score' => 0,
            'grade' => null,
            'reasons' => [],
            'components' => ['sector' => false, 'weekly' => false, 'daily' => false, 'value' => false, 'level_penalty' => false],
            'annotations' => [],
            'downgraded' => false,
        ];
    }
}
