<?php
declare(strict_types=1);

namespace Bank\Backtest;

use Bank\Db;
use Bank\Indicators\Ta;
use Bank\Risk\Tax;
use Bank\Settings;
use Bank\Signal\Gates;

final class Runner
{
    // Pack the historical rows in query order to keep full-universe runs within the PHP memory limit.
    private const BAR_FIELDS = [
        'trade_date', 'open', 'high', 'low', 'close', 'ma20', 'ma30', 'ma60', 'ma120', 'rsi14',
        'macd_dif', 'macd_dea', 'macd_hist', 'boll_upper', 'boll_lower', 'atr20', 'volume_ratio', 'vol_pct_20d', 'weekly_trend',
        'raw_open', 'raw_close', 'raw_pre_close',
    ];

    public function __construct(private Db $db, private Settings $settings)
    {
    }

    /** @param list<string> $codes @return array<string,mixed> */
    public function compare(array $codes, string $start, string $end): array
    {
        $end = self::completedThrough($end);
        $pack = $this->load($codes, $start, $end);
        if (!$pack['sampleDates']) {
            return ['error' => '所选股票在此区间没有可用行情和指标'];
        }
        $out = ['start' => $start, 'end' => $end, 'codes' => $codes, 'strategies' => [], 'warnings' => $pack['warnings']];
        foreach (['basic' => '基础信号', 'enhanced' => '增强信号', 'sized' => '增强信号+仓位'] as $key => $label) {
            $out['strategies'][$key] = $this->simulate($key, $label, $pack) + ['key' => $key, 'label' => $label];
        }
        return $out;
    }

    public static function completedThrough(string $end): string
    {
        return date('H:i') < '15:00' ? min($end, date('Y-m-d', strtotime('yesterday'))) : min($end, date('Y-m-d'));
    }

    /** @param list<string> $codes @return array<string,mixed> */
    public function levelStats(array $codes, string $start, string $end, int $hold = 5): array
    {
        $end = self::completedThrough($end);
        $hold = max(1, $hold);
        if (!$codes) {
            return ['error' => '请选择至少一只股票'];
        }
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $levels = $this->db->rows(
            "SELECT q.ts_code, q.high, q.low, q.close, l.strong_support, l.strong_resistance, l.stop_loss
             FROM daily_quotes q LEFT JOIN price_levels l ON l.ts_code = q.ts_code AND l.trade_date = q.trade_date
             WHERE q.trade_date BETWEEN ? AND ? AND q.ts_code IN ($placeholders) AND q.volume > 0
             ORDER BY q.ts_code, q.trade_date",
            array_merge([$start, $end], $codes)
        );
        $byCode = [];
        foreach ($levels as $row) {
            $byCode[$row['ts_code']][] = $row;
        }
        $buckets = [
            'strong_support' => ['touch' => 0, 'hold' => 0, 'base' => 0],
            'strong_resistance' => ['touch' => 0, 'hold' => 0, 'base' => 0],
            'stop_loss' => ['touch' => 0, 'hold' => 0, 'base' => 0],
        ];
        foreach ($byCode as $rows) {
            $n = count($rows);
            foreach ($rows as $i => $row) {
                $touchIndex = $i + 1;
                if ($touchIndex + $hold >= $n) {
                    break;
                }
                $trigger = $rows[$touchIndex];
                $future = (float) $rows[$touchIndex + $hold]['close'];
                $close = (float) $trigger['close'];
                $low = (float) $trigger['low'];
                $high = (float) $trigger['high'];
                $ss = num_or_null($row['strong_support']);
                $sr = num_or_null($row['strong_resistance']);
                $stop = num_or_null($row['stop_loss']);
                foreach (['strong_support' => $ss, 'strong_resistance' => $sr, 'stop_loss' => $stop] as $name => $level) {
                    if ($level !== null) {
                        $buckets[$name]['base']++;
                    }
                }
                if ($ss !== null && $low <= $ss && $high >= $ss) {
                    $buckets['strong_support']['touch']++;
                    if ($future >= $ss) {
                        $buckets['strong_support']['hold']++;
                    }
                }
                if ($sr !== null && $high >= $sr && $low <= $sr) {
                    $buckets['strong_resistance']['touch']++;
                    if ($future <= $sr) {
                        $buckets['strong_resistance']['hold']++;
                    }
                }
                if ($stop !== null && $close < $stop) {
                    $buckets['stop_loss']['touch']++;
                    if ($future < $close) {
                        $buckets['stop_loss']['hold']++;
                    }
                }
            }
        }
        $summary = [];
        foreach ($buckets as $name => $bucket) {
            $summary[] = [
                'name' => $name,
                'touch_rate' => $bucket['base'] ? $bucket['touch'] / $bucket['base'] : null,
                'hold_rate' => $bucket['touch'] ? $bucket['hold'] / $bucket['touch'] : null,
                'touch' => $bucket['touch'],
                'base' => $bucket['base'],
                'note' => $bucket['touch'] < 5 ? '样本不足，置信度低' : '',
            ];
        }
        if (array_sum(array_column($summary, 'base')) === 0) {
            return ['error' => '所选股票在此区间没有可统计的价格带样本'];
        }
        return ['summary' => $summary, 'hold_days' => $hold, 'evaluation' => 'next_session'];
    }

    /** @return array<string,mixed> */
    public function walkForward(string $code, string $start, string $end): array
    {
        $end = self::completedThrough($end);
        $pack = $this->load([$code], $start, $end);
        $dates = $pack['sampleDates'];
        if (count($dates) < 80) {
            return ['error' => '所选股票的可用行情及指标不足 80 个交易日，无法做分段验证', 'rows' => []];
        }
        $split = (int) floor(count($dates) * 0.7);
        $cut = $dates[$split - 1];
        $oosStart = $dates[$split];
        $rows = [];
        $grid = [
            'ma_pullback' => [20, 30, 60],
            'rsi_low' => [25, 30, 35],
            'atr_stop' => [1.5, 2.0, 2.5],
            'cooldown' => [3, 5, 8],
        ];
        $base = $this->settings->strategyParams();
        foreach ($grid['ma_pullback'] as $ma) {
            foreach ($grid['rsi_low'] as $rsi) {
                foreach ($grid['atr_stop'] as $atr) {
                    foreach ($grid['cooldown'] as $cool) {
                        $params = $base;
                        $params['ma_pullback'] = $ma;
                        $params['rsi_low'] = $rsi;
                        $params['atr_stop'] = $atr;
                        $params['cooldown'] = $cool;
                        $is = $this->simulate('basic', 'wf', $pack, $params, $start, $cut);
                        $oos = $this->simulate('basic', 'wf', $pack, $params, $oosStart, $end);
                        $rows[] = [
                            'ma_pullback' => $ma,
                            'rsi_low' => $rsi,
                            'atr_stop' => $atr,
                            'cooldown' => $cool,
                            'is_return' => $is['metrics']['total_return'],
                            'oos_return' => $oos['metrics']['total_return'],
                            'is_dd' => $is['metrics']['max_drawdown'],
                            'oos_dd' => $oos['metrics']['max_drawdown'],
                            'oos_trades' => $oos['metrics']['trades'],
                            'is_default' => $ma === (int) $base['ma_pullback'] && (float) $rsi === (float) $base['rsi_low']
                                && (float) $atr === (float) $base['atr_stop'] && $cool === (int) $base['cooldown'],
                        ];
                    }
                }
            }
        }
        return [
            'code' => $code,
            'cut' => $cut,
            'rows' => $rows,
            'warnings' => $pack['warnings'],
            'note' => '样本外结果只用于观察参数是否稳定，不会自动替换当前参数。',
        ];
    }

    /** @param list<string> $codes @return array<string,mixed> */
    private function load(array $codes, string $start, string $end): array
    {
        $from = date('Y-m-d', strtotime($start . ' -400 days'));
        $codes = array_values(array_unique(array_filter($codes)));
        if (!$codes) {
            return ['sampleDates' => []];
        }
        $ph = implode(',', array_fill(0, count($codes), '?'));
        $bars = [];
        $sampleDates = [];
        $execution = [];
        $legacy = [];
        $missing = [];
        foreach ($codes as $code) {
            $rows = $this->db->rows(
                'SELECT q.trade_date, q.open, q.high, q.low, q.close,
                        i.ma20, i.ma30, i.ma60, i.ma120, i.rsi14, i.macd_dif, i.macd_dea, i.macd_hist,
                        i.boll_upper, i.boll_lower, i.atr20, i.volume_ratio, i.vol_pct_20d, i.trade_date AS indicator_date
                 FROM daily_quotes q LEFT JOIN indicators i ON i.ts_code = q.ts_code AND i.trade_date = q.trade_date
                 WHERE q.ts_code = ? AND q.trade_date BETWEEN ? AND ? AND q.volume > 0 AND q.open > 0 AND q.close > 0
                 ORDER BY q.trade_date',
                [$code, $from, $end]
            );
            $raw = [];
            foreach ($this->db->rows(
                'SELECT trade_date, open, close, pre_close FROM daily_execution_quotes
                 WHERE ts_code = ? AND trade_date BETWEEN ? AND ?',
                [$code, $start, $end]
            ) as $quote) {
                $raw[$quote['trade_date']] = [(float) $quote['open'], (float) $quote['close'], (float) $quote['pre_close']];
            }
            $weekly = Ta::weeklyTrend($this->db->all(
                'SELECT trade_date, close FROM daily_quotes WHERE ts_code = ? AND trade_date <= ? ORDER BY trade_date',
                [$code, $end]
            ));
            $completeRaw = true;
            $hasSample = false;
            foreach ($rows as $row) {
                $date = $row['trade_date'];
                if ($date >= $start) {
                    if ($row['indicator_date'] !== null) {
                        $sampleDates[$date] = true;
                        $hasSample = true;
                    }
                    $completeRaw = $completeRaw && isset($raw[$date]) && min($raw[$date]) > 0;
                }
                unset($row['indicator_date']);
                $row['weekly_trend'] = $weekly[$date] ?? 'unknown';
                [$row['raw_open'], $row['raw_close'], $row['raw_pre_close']] = $raw[$date] ?? [null, null, null];
                $bars[$code][] = array_values($row);
            }
            if (!$hasSample) {
                unset($bars[$code]);
                $missing[] = $code;
            } elseif ($completeRaw) {
                $execution[$code] = true;
            } else {
                $legacy[] = $code;
            }
        }
        if (!$sampleDates) {
            return ['sampleDates' => []];
        }
        $sampleDates = array_keys($sampleDates);
        sort($sampleDates);
        $warnings = [];
        if ($legacy) {
            $warnings[] = count($legacy) . ' 只股票缺少完整的未复权行情，暂用前复权价估算，未校验涨跌停或计提红利税。同步行情后可重跑。';
        }
        if ($missing) {
            $warnings[] = '区间无可用行情和指标：' . implode('、', $missing);
        }
        $dates = array_column($this->db->all(
            "SELECT DISTINCT trade_date FROM daily_quotes WHERE trade_date BETWEEN :a AND :b AND ts_code <> 'BK0475' ORDER BY trade_date",
            ['a' => $sampleDates[0], 'b' => $end]
        ), 'trade_date');
        $sector = [];
        foreach ($this->db->all('SELECT * FROM sector_status WHERE trade_date BETWEEN :a AND :b', ['a' => $from, 'b' => $end]) as $row) {
            $sector[$row['trade_date']] = $row;
        }
        $flow = [];
        foreach ($this->db->all('SELECT * FROM capital_flow WHERE trade_date BETWEEN :a AND :b', ['a' => $from, 'b' => $end]) as $row) {
            $flow[$row['trade_date']] = $row;
        }
        $levels = [];
        $levelRows = $this->db->rows(
            "SELECT trade_date, ts_code, strong_support, strong_resistance FROM price_levels
             WHERE trade_date BETWEEN ? AND ? AND ts_code IN ($ph)",
            array_merge([$start, $end], $codes)
        );
        foreach ($levelRows as $row) {
            $levels[$row['ts_code']][$row['trade_date']] = [$row['strong_support'], $row['strong_resistance']];
        }
        $valuation = [];
        $valRows = $this->db->rows(
            "SELECT ts_code, trade_date, pb_pct_5y FROM valuation WHERE trade_date BETWEEN ? AND ? AND ts_code IN ($ph)",
            array_merge([$start, $end], $codes)
        );
        foreach ($valRows as $row) {
            $valuation[$row['ts_code']][$row['trade_date']] = num_or_null($row['pb_pct_5y']);
        }
        $divs = [];
        $dividendRecords = [];
        $divRows = $this->db->all(
            "SELECT * FROM dividend_calendar WHERE ts_code IN ($ph) AND ex_date IS NOT NULL",
            $codes
        );
        foreach ($divRows as $row) {
            $code = $row['ts_code'];
            $ex = $row['ex_date'];
            $record = $row['record_date'];
            $dps = (float) $row['dps'];
            $divs[$code][$ex] = $dps;
            if (isset($execution[$code]) && $record && $record < $ex && $dps > 0) {
                $dividendRecords[$record][] = ['code' => $code, 'ex' => $ex, 'pay' => max($ex, $row['pay_date'] ?? $ex), 'dps' => $dps];
            }
        }
        $events = $this->db->all("SELECT * FROM macro_events WHERE event_type = 'lpr' ORDER BY event_date");
        return compact('bars', 'dates', 'sampleDates', 'execution', 'warnings', 'sector', 'flow', 'levels', 'valuation', 'divs', 'dividendRecords', 'events', 'codes')
            + ['start' => $start, 'end' => $end];
    }

    /** @param array<string,mixed> $pack @param array<string,mixed>|null $paramOverride @return array<string,mixed> */
    private function simulate(string $mode, string $label, array $pack, ?array $paramOverride = null, ?string $start = null, ?string $end = null): array
    {
        $params = $paramOverride ?? $this->settings->strategyParams();
        $cost = $this->settings->costParams();
        $start = $start ?? $pack['start'];
        $end = $end ?? $pack['end'];
        $dates = array_values(array_filter(
            $pack['dates'],
            static fn ($d): bool => $d >= $start && $d <= $end
        ));
        $index = [];
        foreach ($pack['bars'] as $code => $rows) {
            foreach ($rows as $i => $row) {
                $index[$code][$row[0]] = $i;
            }
        }
        $cash = 1.0;
        $positions = [];
        $pending = [];
        $equity = [];
        $trades = [];
        $cooldown = [];
        $pnlHist = [];
        $dividendsDue = [];
        $exposureSum = 0.0;
        $limit = (float) $cost['limit_pct'];

        foreach ($dates as $date) {
            $receivable = 0.0;
            foreach ($dividendsDue as $key => $payment) {
                $code = $payment['code'];
                if ($date >= $payment['ex'] && !$payment['accrued']) {
                    if (($positions[$code]['entry_date'] ?? null) === $payment['entry_date']) {
                        $positions[$code]['last_close'] = max(0, $positions[$code]['last_close'] - $payment['dps']);
                    }
                    $dividendsDue[$key]['accrued'] = true;
                }
                if ($date >= $payment['pay']) {
                    $cash += $payment['amount'];
                    unset($dividendsDue[$key]);
                } elseif ($date >= $payment['ex']) {
                    $receivable += $payment['amount'];
                }
            }
            $deferred = [];
            foreach ($pending as $code => $order) {
                $i = $index[$code][$date] ?? null;
                if ($i === null) {
                    if ($order['side'] === 'sell' && isset($positions[$code])) {
                        $deferred[$code] = $order;
                    }
                    continue;
                }
                $bar = self::expandBar($pack['bars'][$code][$i]);
                $useRaw = isset($pack['execution'][$code]);
                $open = $useRaw ? $bar['raw_open'] : (float) $bar['open'];
                $reference = $useRaw ? round($bar['raw_pre_close'] - ($pack['divs'][$code][$date] ?? 0.0), 2) : 0.0;
                $up = $reference > 0 ? round($reference * (1 + $limit), 2) : INF;
                $down = $reference > 0 ? round($reference * (1 - $limit), 2) : 0.0;
                if ($order['side'] === 'buy') {
                    if (isset($positions[$code]) || $open >= $up - 0.001) {
                        continue;
                    }
                    $slip = 1 + $cost['slippage'] + $cost['impact'];
                    $price = min($up, $open * $slip);
                    $alloc = min($cash, max(0, (float) $order['weight']) * ($equity ? (float) end($equity)['equity'] : 1.0));
                    if ($alloc < 0.002 || $price <= 0) {
                        continue;
                    }
                    $shares = $alloc / (1 + $cost['commission']) / $price;
                    $cash -= $alloc;
                    $positions[$code] = [
                        'shares' => $shares,
                        'cost_basis' => $alloc,
                        'entry' => (float) $bar['open'] * $price / $open,
                        'entry_date' => $date,
                        'peak' => (float) $bar['high'],
                        'last_close' => $useRaw ? $bar['raw_close'] : (float) $bar['close'],
                        'dividends' => 0.0,
                    ];
                } elseif (isset($positions[$code])) {
                    if ($open <= $down + 0.001) {
                        $deferred[$code] = $order;
                        continue;
                    }
                    $pos = $positions[$code];
                    $price = max($down, $open * (1 - $cost['slippage'] - $cost['impact']));
                    $gross = $pos['shares'] * $price;
                    $fee = $gross * ($cost['commission'] + $cost['stamp']);
                    $hold = (int) (new \DateTimeImmutable($pos['entry_date']))->diff(new \DateTimeImmutable($date))->days;
                    $tax = $pos['dividends'] > 0 ? $pos['dividends'] * Tax::rateForDates($pos['entry_date'], $date) : 0.0;
                    $proceeds = $gross - $fee - $tax;
                    $cash += $proceeds;
                    $pnl = (($proceeds + $pos['dividends']) / $pos['cost_basis'] - 1) * 100;
                    $trades[] = [
                        'ts_code' => $code,
                        'entry_date' => $pos['entry_date'],
                        'exit_date' => $date,
                        'pnl_pct' => $pnl,
                        'hold_days' => $hold,
                        'stopped' => $order['reason'] === 'stop',
                        'lpr' => $this->lprRegime($pack['events'], $pos['entry_date']),
                        'market' => $this->marketRegime($pack['sector'][$pos['entry_date']] ?? null),
                        'flow' => $this->flowRegime($pack['flow'][$pos['entry_date']] ?? null),
                    ];
                    $pnlHist[$code][] = $pnl;
                    unset($positions[$code]);
                }
            }
            $pending = $deferred;

            foreach ($pack['dividendRecords'][$date] ?? [] as $dividend) {
                $code = $dividend['code'];
                if (!isset($positions[$code])) {
                    continue;
                }
                $amount = $positions[$code]['shares'] * $dividend['dps'];
                $positions[$code]['dividends'] += $amount;
                $dividendsDue[] = $dividend + ['amount' => $amount, 'entry_date' => $positions[$code]['entry_date'], 'accrued' => false];
            }

            $marketValue = 0.0;
            foreach ($positions as $code => $pos) {
                $i = $index[$code][$date] ?? null;
                if ($i !== null) {
                    $bar = self::expandBar($pack['bars'][$code][$i]);
                    $positions[$code]['peak'] = max($pos['peak'], (float) $bar['high']);
                    $positions[$code]['last_close'] = isset($pack['execution'][$code]) ? $bar['raw_close'] : (float) $bar['close'];
                }
                $marketValue += $pos['shares'] * $positions[$code]['last_close'];
            }
            $eq = $cash + $marketValue + $receivable;
            $equity[] = ['date' => $date, 'equity' => $eq];
            $exposureSum += $eq > 0 ? $marketValue / $eq : 0;

            $buys = [];
            foreach ($pack['codes'] as $code) {
                $i = $index[$code][$date] ?? null;
                if ($i === null || $i < 5 || isset($pending[$code])) {
                    continue;
                }
                $window = array_map(self::expandBar(...), array_slice($pack['bars'][$code], max(0, $i - 40), min(41, $i + 1)));
                $bar = $window[count($window) - 1];
                $inPos = isset($positions[$code]);
                $decision = $this->decide($mode, $window, $bar, $pack, $date, $code, $inPos ? $positions[$code] : null, $params);
                if ($decision['direction'] === null) {
                    continue;
                }
                if (!$this->cool($cooldown, $code, $decision['direction'], $date, (float) $bar['close'], (float) ($bar['atr20'] ?? 0), (int) $params['cooldown'], $index[$code])) {
                    continue;
                }
                $cooldown[$code . '|' . $decision['direction']] = ['date' => $date, 'price' => (float) $bar['close']];
                if ($decision['direction'] === 'buy' && !$inPos) {
                    $weight = 0.10;
                    if ($mode === 'sized') {
                        $weight = $this->sizeWeight($code, $pnlHist[$code] ?? [], $bar, $pack, $date, $params);
                    }
                    $buys[] = ['code' => $code, 'side' => 'buy', 'weight' => $weight, 'reason' => 'buy'];
                } elseif (in_array($decision['direction'], ['sell', 'stop'], true) && $inPos) {
                    $pending[$code] = ['side' => 'sell', 'reason' => $decision['direction']];
                }
            }
            $sumW = array_sum(array_column($buys, 'weight'));
            if ($sumW > 1) {
                foreach ($buys as &$buy) {
                    $buy['weight'] /= $sumW;
                }
                unset($buy);
            }
            foreach ($buys as $buy) {
                $pending[$buy['code']] = $buy;
            }
        }

        $metrics = $this->metrics($equity, $trades, $exposureSum);
        return [
            'label' => $label,
            'metrics' => $metrics,
            'equity' => $this->thin($equity),
            'groups' => $this->groups($trades),
            'trades' => array_slice($trades, -30),
        ];
    }

    private static function expandBar(array $bar): array
    {
        return array_combine(self::BAR_FIELDS, $bar);
    }

    /** @param list<array<string,mixed>> $window @param array<string,mixed> $bar @param array<string,mixed> $pack @param array<string,mixed>|null $position @param array<string,mixed> $params @return array{direction:?string} */
    private function decide(string $mode, array $window, array $bar, array $pack, string $date, string $code, ?array $position, array $params): array
    {
        $techParams = $params;
        $techParams['_in_position'] = $position !== null;
        $techParams['_entry'] = $position['entry'] ?? 0;
        $techParams['_peak'] = $position['peak'] ?? ($position['entry'] ?? 0);
        $techParams['_sector'] = 'pass';
        if ($mode === 'basic') {
            $tech = Gates::technical($window, $techParams);
            if ($position && $tech['stop']) {
                return ['direction' => 'stop'];
            }
            if ($tech['sell']) {
                return ['direction' => 'sell'];
            }
            if ($tech['buy']) {
                return ['direction' => 'buy'];
            }
            return ['direction' => null];
        }
        $levels = $pack['levels'][$code][$date] ?? null;
        $close = (float) $bar['close'];
        $ctx = [
            'sector_regime' => $pack['sector'][$date]['regime'] ?? 'unknown',
            'weekly_trend' => $bar['weekly_trend'] ?? 'unknown',
            'pb_pct' => $pack['valuation'][$code][$date] ?? null,
            'north_5d' => isset($pack['flow'][$date]) ? num_or_null($pack['flow'][$date]['north_sum_5d']) : null,
            'etf_5d' => isset($pack['flow'][$date]) ? num_or_null($pack['flow'][$date]['bank_etf_sum_5d']) : null,
            'macro_window' => $this->inMacroWindow($pack['events'], $date),
            'exdiv_window' => $this->nearExdiv($pack['divs'][$code] ?? [], $date),
            'in_position' => $position !== null,
            'entry_price' => $position['entry'] ?? null,
            'peak_price' => $position['peak'] ?? null,
            'below_strong_support' => isset($levels[0]) && $close < (float) $levels[0],
            'above_strong_resistance' => isset($levels[1]) && $close > (float) $levels[1],
        ];
        $decision = Gates::evaluate($window, $ctx, $params);
        if ($decision['direction'] === 'buy' && ($decision['downgraded'] || $decision['grade'] === 'observe')) {
            return ['direction' => null];
        }
        if (in_array($decision['direction'], ['sell', 'stop'], true) && $decision['grade'] === 'observe' && $position === null) {
            return ['direction' => null];
        }
        return ['direction' => $decision['direction']];
    }

    /** @param array<string,array{date:string,price:float}> $cooldown @param array<string,int> $dateIndex */
    private function cool(array &$cooldown, string $code, string $direction, string $date, float $price, float $atr, int $days, array $dateIndex): bool
    {
        $key = $code . '|' . $direction;
        if (!isset($cooldown[$key])) {
            return true;
        }
        $last = $cooldown[$key];
        $now = $dateIndex[$date] ?? 0;
        $prev = $dateIndex[$last['date']] ?? 0;
        $gapOk = ($now - $prev) >= $days;
        $far = $atr <= 0 || abs($price - $last['price']) >= 0.5 * $atr;
        return $gapOk && $far;
    }

    /** @param list<float> $hist @param array<string,mixed> $bar @param array<string,mixed> $pack @param array<string,mixed> $params */
    private function sizeWeight(string $code, array $hist, array $bar, array $pack, string $date, array $params): float
    {
        $p = (float) $params['kelly_p'];
        $b = (float) $params['kelly_b'];
        if (count($hist) >= 20) {
            $recent = array_slice($hist, -20);
            $wins = array_values(array_filter($recent, static fn (float $v): bool => $v >= 0));
            $losses = array_values(array_filter($recent, static fn (float $v): bool => $v < 0));
            $p = count($wins) / count($recent);
            $avgW = $wins ? array_sum($wins) / count($wins) : 0;
            $avgL = $losses ? abs(array_sum($losses) / count($losses)) : 0;
            $b = $avgL > 0 ? $avgW / $avgL : $b;
        }
        $atrs = [];
        foreach ($pack['bars'][$code] as $values) {
            $row = self::expandBar($values);
            if ($row['trade_date'] > $date) {
                break;
            }
            if ($row['atr20'] !== null) {
                $atrs[] = (float) $row['atr20'];
            }
        }
        sort($atrs);
        $median = $atrs ? $atrs[(int) floor((count($atrs) - 1) / 2)] : (float) ($bar['atr20'] ?? 0.01);
        $sized = \Bank\Risk\Sizer::compute(
            $p,
            $b,
            $median,
            max((float) ($bar['atr20'] ?? 0.01), 0.0001),
            $pack['valuation'][$code][$date] ?? null,
            (float) $params['position_cap'],
            (float) $params['position_floor']
        );
        return $sized['fraction'];
    }

    /** @param list<array{date:string,equity:float}> $equity @param list<array<string,mixed>> $trades */
    private function metrics(array $equity, array $trades, float $exposureSum): array
    {
        if (!$equity) {
            return ['total_return' => 0, 'annualized' => 0, 'max_drawdown' => 0, 'sharpe' => 0, 'win_rate' => null, 'payoff' => null, 'trades' => 0, 'exposure' => 0, 'expectancy' => null];
        }
        $start = (float) $equity[0]['equity'];
        $end = (float) $equity[count($equity) - 1]['equity'];
        $total = $start > 0 ? $end / $start - 1 : 0;
        $rets = [];
        for ($i = 1; $i < count($equity); $i++) {
            $prev = (float) $equity[$i - 1]['equity'];
            $rets[] = $prev > 0 ? (float) $equity[$i]['equity'] / $prev - 1 : 0;
        }
        $n = max(count($rets), 1);
        $ann = $start > 0 && $end > 0 ? ($end / $start) ** (252 / $n) - 1 : 0;
        $peak = 0.0;
        $maxDd = 0.0;
        foreach ($equity as $point) {
            $peak = max($peak, (float) $point['equity']);
            if ($peak > 0) {
                $maxDd = min($maxDd, (float) $point['equity'] / $peak - 1);
            }
        }
        $mean = $rets ? array_sum($rets) / count($rets) : 0;
        $var = 0.0;
        foreach ($rets as $ret) {
            $var += ($ret - $mean) ** 2;
        }
        $std = count($rets) > 1 ? sqrt($var / (count($rets) - 1)) : 0;
        $sharpe = $std > 0 ? $mean / $std * sqrt(252) : 0;
        $wins = array_values(array_filter($trades, static fn (array $t): bool => $t['pnl_pct'] >= 0));
        $losses = array_values(array_filter($trades, static fn (array $t): bool => $t['pnl_pct'] < 0));
        $avgW = $wins ? array_sum(array_column($wins, 'pnl_pct')) / count($wins) : 0;
        $avgL = $losses ? abs(array_sum(array_column($losses, 'pnl_pct')) / count($losses)) : 0;
        $expect = $trades ? array_sum(array_column($trades, 'pnl_pct')) / count($trades) : null;
        return [
            'total_return' => $total,
            'annualized' => $ann,
            'max_drawdown' => $maxDd,
            'sharpe' => $sharpe,
            'win_rate' => $trades ? count($wins) / count($trades) : null,
            'payoff' => $avgL > 0 ? $avgW / $avgL : null,
            'trades' => count($trades),
            'exposure' => count($equity) ? $exposureSum / count($equity) : 0,
            'expectancy' => $expect,
        ];
    }

    /** @param list<array<string,mixed>> $trades @return list<array<string,mixed>> */
    private function groups(array $trades): array
    {
        $buckets = [];
        foreach ($trades as $trade) {
            $key = $trade['lpr'] . ' / ' . $trade['market'];
            $buckets[$key][] = $trade;
        }
        $out = [];
        foreach ($buckets as $name => $items) {
            $wins = array_values(array_filter($items, static fn (array $t): bool => $t['pnl_pct'] >= 0));
            $losses = array_values(array_filter($items, static fn (array $t): bool => $t['pnl_pct'] < 0));
            $avgW = $wins ? array_sum(array_column($wins, 'pnl_pct')) / count($wins) : 0;
            $avgL = $losses ? abs(array_sum(array_column($losses, 'pnl_pct')) / count($losses)) : 0;
            $out[] = [
                'name' => $name,
                'trades' => count($items),
                'win_rate' => count($wins) / count($items),
                'payoff' => $avgL > 0 ? $avgW / $avgL : null,
                'avg_pnl' => array_sum(array_column($items, 'pnl_pct')) / count($items),
                'note' => count($items) < 5 ? '样本不足，置信度低' : '',
            ];
        }
        return $out;
    }

    /** @param list<array{date:string,equity:float}> $equity */
    private function thin(array $equity): array
    {
        $n = count($equity);
        if ($n <= 400) {
            return $equity;
        }
        $step = (int) ceil($n / 400);
        $out = [];
        foreach ($equity as $i => $point) {
            if ($i % $step === 0 || $i === $n - 1) {
                $out[] = $point;
            }
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $events */
    private function lprRegime(array $events, string $date): string
    {
        $prev = null;
        $current = '未知';
        foreach ($events as $event) {
            if ((string) $event['event_date'] > $date) {
                break;
            }
            $actual = num_or_null($event['actual_value'] ?? null);
            $previous = num_or_null($event['previous_value'] ?? null);
            if ($actual !== null && $previous !== null) {
                if ($actual < $previous - 0.0001) {
                    $current = '降息期';
                } elseif ($actual > $previous + 0.0001) {
                    $current = '加息期';
                } else {
                    $current = '持平期';
                }
            }
            $prev = $actual;
        }
        return $current;
    }

    /** @param array<string,mixed>|null $sector */
    private function marketRegime(?array $sector): string
    {
        if (!$sector || $sector['ret_60d'] === null) {
            return '未知';
        }
        $ret = (float) $sector['ret_60d'];
        $vol = num_or_null($sector['vol_pct_20d'] ?? null);
        if ($ret <= -0.08) {
            return '调整期';
        }
        if (abs($ret) >= 0.08 && ($vol === null || $vol < 70)) {
            return '趋势市';
        }
        return '震荡市';
    }

    /** @param array<string,mixed>|null $flow */
    private function flowRegime(?array $flow): string
    {
        if (!$flow) {
            return '未知';
        }
        $bank = num_or_null($flow['bank_etf_sum_5d'] ?? null);
        $broad = num_or_null($flow['broad_etf_sum_5d'] ?? null);
        if ($bank !== null && $bank > 0) {
            return '行业流入';
        }
        if ($broad !== null && $broad > 0) {
            return '宽基流入';
        }
        if ($broad !== null && $broad < 0) {
            return '宽基流出';
        }
        return '未知';
    }

    /** @param list<array<string,mixed>> $events */
    private function inMacroWindow(array $events, string $date): bool
    {
        foreach ($events as $event) {
            $diff = abs((strtotime($date) - strtotime((string) $event['event_date'])) / 86400);
            if ($diff <= 3) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,float> $divs */
    private function nearExdiv(array $divs, string $date): bool
    {
        $ts = strtotime($date);
        foreach ($divs as $ex => $_) {
            if (abs(($ts - strtotime((string) $ex)) / 86400) <= 5) {
                return true;
            }
        }
        return false;
    }
}
