<?php
declare(strict_types=1);

namespace Bank\Factors;

use Bank\Db;
use Bank\Indicators\Ta;
use Bank\Price\Levels;
use Bank\Settings;

final class Calculator
{
    public function __construct(private Db $db)
    {
    }

    public function rebuild(?Settings $settings = null): array
    {
        $settings ??= new Settings($this->db);
        $kWeak = $settings->getFloat('strategy.k_weak', 0.3);
        $kStrong = $settings->getFloat('strategy.k_strong', 0.5);
        $index = $this->rebuildSymbol('BK0475', null, $kWeak, $kStrong);
        $banks = $this->db->all('SELECT ts_code FROM stocks WHERE enabled = 1 AND is_index = 0 ORDER BY sort_order');
        $count = 0;
        foreach ($banks as $row) {
            $this->rebuildSymbol((string) $row['ts_code'], $index['closes'], $kWeak, $kStrong);
            $count++;
        }
        $valuations = $this->rebuildValuationPercentiles();
        return ['stocks' => $count, 'index_bars' => $index['bars'], 'valuations' => $valuations];
    }

    /** @param array<string,float>|null $indexCloses @return array{bars:int,closes:array<string,float>} */
    private function rebuildSymbol(string $tsCode, ?array $indexCloses, float $kWeak, float $kStrong): array
    {
        $quotes = $this->db->all(
            'SELECT trade_date, open, high, low, close, volume FROM daily_quotes WHERE ts_code = :code ORDER BY trade_date',
            ['code' => $tsCode]
        );
        $closesMap = [];
        if (!$quotes) {
            return ['bars' => 0, 'closes' => $closesMap];
        }
        $close = [];
        $high = [];
        $low = [];
        $volume = [];
        foreach ($quotes as $i => $row) {
            $close[$i] = (float) $row['close'];
            $high[$i] = (float) $row['high'];
            $low[$i] = (float) $row['low'];
            $volume[$i] = (float) $row['volume'];
            $closesMap[(string) $row['trade_date']] = $close[$i];
        }
        $ma20 = Ta::sma($close, 20);
        $ma30 = Ta::sma($close, 30);
        $ma60 = Ta::sma($close, 60);
        $ma120 = Ta::sma($close, 120);
        $ema12 = Ta::ema($close, 12);
        $ema30 = Ta::ema($close, 30);
        $rsi = Ta::rsi($close, 14);
        $macd = Ta::macd($close, 12, 26, 9);
        $boll = Ta::boll($close, 20, 2.0);
        $atr = Ta::atr($high, $low, $close, 20);
        $volMa = Ta::sma($volume, 5);
        $weekly = Ta::weeklyTrend($quotes);
        $volPct = $this->volPercentile($close);
        $isIndex = $tsCode === 'BK0475';

        $this->db->transaction(function () use ($quotes, $tsCode, $ma20, $ma30, $ma60, $ma120, $ema12, $ema30, $rsi, $macd, $boll, $atr, $volMa, $volume, $weekly, $volPct, $indexCloses, $close, $high, $low, $isIndex, $kWeak, $kStrong): void {
            foreach ($quotes as $i => $row) {
                $date = (string) $row['trade_date'];
                $prevVol = null;
                if ($i >= 5) {
                    $sum = 0.0;
                    for ($k = $i - 5; $k < $i; $k++) {
                        $sum += $volume[$k];
                    }
                    $prevVol = $sum / 5;
                }
                $ratio = ($prevVol && $prevVol > 0) ? $volume[$i] / $prevVol : null;
                $rs = null;
                if ($indexCloses && $i >= 19) {
                    $series = [];
                    for ($k = $i - 19; $k <= $i; $k++) {
                        $d = (string) $quotes[$k]['trade_date'];
                        $ix = $indexCloses[$d] ?? null;
                        if ($ix === null || $ix == 0.0) {
                            $series = [];
                            break;
                        }
                        $series[] = $close[$k] / $ix;
                    }
                    if (count($series) === 20) {
                        $rs = Ta::linregSlope($series);
                    }
                }
                $this->db->upsert('indicators', [
                    'trade_date' => $date,
                    'ts_code' => $tsCode,
                    'ma20' => $this->r($ma20[$i]),
                    'ma30' => $this->r($ma30[$i]),
                    'ma60' => $this->r($ma60[$i]),
                    'ma120' => $this->r($ma120[$i]),
                    'ema12' => $this->r($ema12[$i]),
                    'ema30' => $this->r($ema30[$i]),
                    'rsi14' => $this->r($rsi[$i]),
                    'macd_dif' => $this->r($macd['dif'][$i]),
                    'macd_dea' => $this->r($macd['dea'][$i]),
                    'macd_hist' => $this->r($macd['hist'][$i]),
                    'boll_mid' => $this->r($boll['mid'][$i]),
                    'boll_upper' => $this->r($boll['upper'][$i]),
                    'boll_lower' => $this->r($boll['lower'][$i]),
                    'atr20' => $this->r($atr[$i]),
                    'vol_ma5' => $this->r($volMa[$i]),
                    'volume_ratio' => $this->r($ratio),
                    'vol_pct_20d' => $this->r($volPct[$i]),
                    'weekly_trend' => $weekly[$date] ?? 'unknown',
                    'rs_slope_20d' => $this->r($rs),
                ], ['trade_date', 'ts_code']);

                if ($isIndex && $ma60[$i] !== null && $ma120[$i] !== null) {
                    $slope = null;
                    if ($i >= 5 && $ma60[$i - 5] !== null && $ma60[$i - 5] != 0.0) {
                        $slope = ($ma60[$i] - $ma60[$i - 5]) / $ma60[$i - 5];
                    }
                    $regime = 'neutral';
                    if ($slope !== null && $close[$i] > $ma120[$i] && $slope > 0.001) {
                        $regime = 'tailwind';
                    } elseif ($slope !== null && $close[$i] < $ma120[$i] && $slope < -0.001) {
                        $regime = 'headwind';
                    }
                    $ret60 = null;
                    if ($i >= 60 && $close[$i - 60] > 0) {
                        $ret60 = $close[$i] / $close[$i - 60] - 1;
                    }
                    $this->db->upsert('sector_status', [
                        'trade_date' => $date,
                        'index_code' => 'BK0475',
                        'close' => $close[$i],
                        'ma60' => $this->r($ma60[$i]),
                        'ma120' => $this->r($ma120[$i]),
                        'ma60_slope' => $this->r($slope),
                        'regime' => $regime,
                        'vol_pct_20d' => $this->r($volPct[$i]),
                        'ret_60d' => $this->r($ret60),
                    ], ['trade_date']);
                }

                if (!$isIndex && $i >= 1 && $atr[$i] !== null && $atr[$i] > 0) {
                    $from = max(0, $i - 23);
                    $len = $i - $from + 1;
                    [$swingHigh, $swingLow] = Levels::swings(array_slice($high, $from, $len), array_slice($low, $from, $len), 3);
                    $levels = Levels::compute(
                        $high[$i - 1],
                        $low[$i - 1],
                        $close[$i - 1],
                        (float) $atr[$i],
                        $swingHigh,
                        $swingLow,
                        $close[$i],
                        3.0,
                        kWeak: $kWeak,
                        kStrong: $kStrong
                    );
                    $sellHint = $boll['upper'][$i] !== null && $close[$i] >= $boll['upper'][$i];
                    $levels['trade_date'] = $date;
                    $levels['ts_code'] = $tsCode;
                    $levels['location_tag'] = Levels::location($close[$i], $levels);
                    $levels['caution'] = Levels::caution($close[$i], $levels, $sellHint);
                    foreach ($levels as $key => $value) {
                        if (is_float($value)) {
                            $levels[$key] = round($value, 4);
                        }
                    }
                    $this->db->upsert('price_levels', $levels, ['trade_date', 'ts_code']);
                }
            }
        });
        return ['bars' => count($quotes), 'closes' => $closesMap];
    }

    public function rebuildValuationPercentiles(): int
    {
        $codes = $this->db->all('SELECT DISTINCT ts_code FROM valuation');
        $updated = 0;
        foreach ($codes as $codeRow) {
            $code = (string) $codeRow['ts_code'];
            $rows = $this->db->all(
                'SELECT trade_date, pb, pe_ttm, div_yield FROM valuation WHERE ts_code = :code ORDER BY trade_date',
                ['code' => $code]
            );
            $pb = array_map(static fn (array $r): ?float => num_or_null($r['pb']), $rows);
            $pe = array_map(static fn (array $r): ?float => num_or_null($r['pe_ttm']), $rows);
            $dy = array_map(static fn (array $r): ?float => num_or_null($r['div_yield']), $rows);
            $this->db->transaction(function () use ($rows, $pb, $pe, $dy, $code, &$updated): void {
                foreach ($rows as $i => $row) {
                    $from = max(0, $i - 1259);
                    $pbPct = $this->rank($pb, $from, $i);
                    $pePct = $this->rank($pe, $from, $i);
                    $dyPct = $this->rank($dy, $from, $i);
                    $this->db->exec(
                        'UPDATE valuation SET pb_pct_5y = :pb, pe_pct_5y = :pe, div_pct_5y = :dy WHERE ts_code = :code AND trade_date = :date',
                        [
                            'pb' => $pbPct,
                            'pe' => $pePct,
                            'dy' => $dyPct,
                            'code' => $code,
                            'date' => $row['trade_date'],
                        ]
                    );
                    $updated++;
                }
            });
        }
        return $updated;
    }

    /** @param list<float|null> $values */
    private function rank(array $values, int $from, int $to): ?float
    {
        if ($values[$to] === null) {
            return null;
        }
        $window = array_slice($values, $from, $to - $from + 1);
        $clean = array_values(array_filter($window, static fn (?float $v): bool => $v !== null));
        if (count($clean) < 120) {
            return null;
        }
        return Ta::percentileRank($clean, (float) $values[$to]);
    }

    /** @param list<float> $close @return list<float|null> */
    private function volPercentile(array $close): array
    {
        $n = count($close);
        $ret = array_fill(0, $n, null);
        for ($i = 1; $i < $n; $i++) {
            if ($close[$i - 1] > 0 && $close[$i] > 0) {
                $ret[$i] = log($close[$i] / $close[$i - 1]);
            }
        }
        $realized = array_fill(0, $n, null);
        $history = [];
        $out = array_fill(0, $n, null);
        for ($i = 0; $i < $n; $i++) {
            if ($i >= 20) {
                $slice = array_slice($ret, $i - 19, 20);
                if (!in_array(null, $slice, true)) {
                    $mean = array_sum($slice) / 20;
                    $var = 0.0;
                    foreach ($slice as $value) {
                        $var += ($value - $mean) ** 2;
                    }
                    $realized[$i] = sqrt($var / 19) * sqrt(252);
                    $history[] = $realized[$i];
                    if (count($history) >= 60) {
                        $out[$i] = Ta::percentileRank($history, $realized[$i]);
                    }
                }
            }
        }
        return $out;
    }

    private function r(?float $value): ?float
    {
        return $value === null ? null : round($value, 6);
    }
}
