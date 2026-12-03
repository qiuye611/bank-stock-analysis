<?php
declare(strict_types=1);

namespace Bank\Data;

use Bank\Db;
use Bank\Universe;

final class EastMoney
{
    private const ADJUSTMENT_KEY = 'data.quote_adjustment.';

    public function __construct(private Db $db, private Http $http = new Http())
    {
    }

    public function syncQuotes(?callable $progress = null, ?string $closeDate = null, array $suspended = [], int $adjustment = 1): array
    {
        $stocks = $this->db->all(
            'SELECT ts_code, name, is_index FROM stocks WHERE enabled = 1 OR ts_code = :index ORDER BY is_index DESC, sort_order',
            ['index' => $closeDate === null ? '' : 'BK0475']
        );
        if ($closeDate !== null) {
            $coverage = $this->closeCoverage($closeDate, $suspended, $adjustment);
            $pending = array_merge(['BK0475'], $coverage['missing_adjusted'], $coverage['missing_execution']);
            $stocks = array_filter($stocks, static fn (array $stock): bool => in_array($stock['ts_code'], $pending, true));
        }
        $saved = 0;
        $stockSaved = 0;
        $executionSaved = 0;
        $failed = [];
        $executionFailed = [];
        foreach ($stocks as $stock) {
            $code = (string) $stock['ts_code'];
            $secid = Universe::secid($code);
            $isIndex = (int) $stock['is_index'] === 1;
            $mode = $isIndex ? 1 : $adjustment;
            $label = [0 => '不复权', 1 => '前复权', 2 => '后复权'][$mode];
            $rows = $this->kline($secid, $mode, $closeDate);
            if (!$rows || ($closeDate !== null && !$this->hasClosingBar($rows, $closeDate))) {
                $failed[] = $code;
                if ($progress) {
                    $progress($code . ($closeDate === null ? ' ' . $label . '日线为空' : ' 缺少 ' . $closeDate . ' ' . $label . '收盘行情'));
                }
                continue;
            }
            if (!$isIndex && !$this->canUseAdjustment($code, $mode, $rows)) {
                $failed[] = $code;
                if ($progress) {
                    $progress($code . ' 历史行情未补齐，暂无法切换到' . $label);
                }
                continue;
            }
            $rawRows = [];
            if (!$isIndex) {
                if ($progress && $mode !== 0) {
                    $progress($code . ' 已取得' . $label . '日线 ' . count($rows) . ' 根，正在拉取未复权行情');
                }
                $rawRows = $mode === 0 ? $rows : $this->kline($secid, 0, $closeDate);
                if (!$rawRows || ($closeDate !== null && !$this->hasClosingBar($rawRows, $closeDate))) {
                    $executionFailed[] = $code;
                    if ($closeDate !== null) {
                        if ($progress) {
                            $progress($code . ' 缺少 ' . $closeDate . ' 未复权收盘行情');
                        }
                        continue;
                    }
                    if ($progress) {
                        $progress($code . ' 未复权行情为空，本轮保存' . $label . '日线');
                    }
                }
            }
            $this->db->transaction(function () use ($rows, $rawRows, $code, $mode, $isIndex, &$saved, &$executionSaved): void {
                $prev = null;
                foreach ($rows as $row) {
                    $pct = $prev && $prev > 0 ? ($row['close'] / $prev - 1) * 100 : ($row['pct'] ?? null);
                    $this->db->upsert('daily_quotes', [
                        'trade_date' => $row['date'],
                        'ts_code' => $code,
                        'open' => $row['open'],
                        'high' => $row['high'],
                        'low' => $row['low'],
                        'close' => $row['close'],
                        'volume' => $row['volume'],
                        'amount' => $row['amount'],
                        'pct_chg' => $pct,
                        'pre_close' => $prev,
                    ], ['trade_date', 'ts_code']);
                    $prev = $row['close'];
                    $saved++;
                }
                $executionSaved += $this->saveExecutionQuotes($code, $rawRows);
                if (!$isIndex) {
                    $this->db->upsert('settings', ['k' => self::ADJUSTMENT_KEY . $code, 'v' => (string) $mode], ['k']);
                }
            });
            if (!$isIndex) {
                $stockSaved += count($rows);
            }
            if ($progress) {
                $progress($stock['name'] . ' 行情 ' . count($rows) . ' 根');
            }
            usleep(120000);
        }
        return [
            'rows' => $saved, 'stock_rows' => $stockSaved, 'failed' => $failed,
            'execution_rows' => $executionSaved, 'execution_failed' => $executionFailed,
        ];
    }

    public function closeCoverage(string $date, array $suspended = [], int $adjustment = 1): array
    {
        $stocks = $this->db->all(
            'SELECT s.ts_code, q.ts_code AS adjusted, x.ts_code AS execution
             FROM stocks s
             LEFT JOIN daily_quotes q ON q.ts_code = s.ts_code AND q.trade_date = :adjusted_date
                AND q.open > 0 AND q.close > 0 AND q.volume > 0
             LEFT JOIN daily_execution_quotes x ON x.ts_code = s.ts_code AND x.trade_date = :execution_date
                AND x.open > 0 AND x.close > 0 AND x.pre_close > 0
             WHERE s.enabled = 1 AND s.is_index = 0 ORDER BY s.sort_order',
            ['adjusted_date' => $date, 'execution_date' => $date]
        );
        $active = array_filter($stocks, static fn (array $stock): bool => !in_array($stock['ts_code'], $suspended, true));
        $quoteModes = array_column($this->db->all('SELECT k, v FROM settings WHERE k LIKE ?', [self::ADJUSTMENT_KEY . '%']), 'v', 'k');
        $missingAdjusted = array_column(array_filter(
            $active,
            static fn (array $stock): bool => $stock['adjusted'] === null
                || (int) ($quoteModes[self::ADJUSTMENT_KEY . $stock['ts_code']] ?? 1) !== $adjustment
        ), 'ts_code');
        $missingExecution = array_column(array_filter($active, static fn (array $stock): bool => $stock['execution'] === null), 'ts_code');
        $index = $this->db->value(
            "SELECT ts_code FROM daily_quotes WHERE ts_code = 'BK0475' AND trade_date = :date AND open > 0 AND close > 0 AND volume > 0",
            ['date' => $date]
        ) !== null;
        return [
            'date' => $date,
            'adjustment' => ['raw', 'qfq', 'hfq'][$adjustment],
            'expected_banks' => count($active),
            'suspended' => array_values(array_intersect(array_column($stocks, 'ts_code'), $suspended)),
            'adjusted_banks' => count($active) - count($missingAdjusted),
            'execution_banks' => count($active) - count($missingExecution),
            'missing_adjusted' => $missingAdjusted,
            'missing_execution' => $missingExecution,
            'index_present' => $index,
            'ready' => $index && count($active) > 0 && !$missingAdjusted && !$missingExecution,
        ];
    }

    private function canUseAdjustment(string $code, int $mode, array $rows): bool
    {
        $savedMode = $this->db->value('SELECT v FROM settings WHERE k = ?', [self::ADJUSTMENT_KEY . $code]);
        if ((int) ($savedMode ?? 1) === $mode) {
            return true;
        }
        $dates = array_column($this->db->all('SELECT trade_date FROM daily_quotes WHERE ts_code = ?', [$code]), 'trade_date');
        return !array_diff($dates, array_column($rows, 'date'));
    }

    private function hasClosingBar(array $rows, string $date): bool
    {
        $last = $rows[array_key_last($rows)] ?? null;
        return $last !== null && $last['date'] === $date && $last['open'] > 0 && $last['volume'] > 0;
    }

    /** @param list<array{date:string,open:float,close:float,change:?float}> $rows */
    private function saveExecutionQuotes(string $code, array $rows): int
    {
        $saved = 0;
        $previous = null;
        $today = date('Y-m-d');
        $isSessionOpen = date('H:i') < '15:00';
        foreach ($rows as $row) {
            // EastMoney's f60 compares with the previous unadjusted close, even on cash ex-dividend dates.
            $preClose = $previous ?? ($row['change'] === null ? 0 : round($row['close'] - $row['change'], 2));
            $previous = $row['close'];
            if ($preClose <= 0 || $row['open'] <= 0 || ($isSessionOpen && $row['date'] === $today)) {
                continue;
            }
            $this->db->upsert('daily_execution_quotes', [
                'ts_code' => $code,
                'trade_date' => $row['date'],
                'open' => $row['open'],
                'close' => $row['close'],
                'pre_close' => $preClose,
            ], ['ts_code', 'trade_date']);
            $saved++;
        }
        return $saved;
    }

    public function syncValuation(callable $progress = null): array
    {
        $stocks = $this->db->all('SELECT ts_code, name FROM stocks WHERE enabled = 1 AND is_index = 0');
        $saved = 0;
        $failed = [];
        foreach ($stocks as $stock) {
            $code = (string) $stock['ts_code'];
            $symbol = Universe::symbol($code);
            $rows = $this->valuationRows($symbol);
            if (!$rows) {
                $failed[] = $code;
                continue;
            }
            $this->db->transaction(function () use ($rows, $code, &$saved): void {
                foreach ($rows as $row) {
                    $this->db->upsert('valuation', [
                        'trade_date' => $row['date'],
                        'ts_code' => $code,
                        'pb' => $row['pb'],
                        'pe_ttm' => $row['pe'],
                        'div_yield' => $row['div'],
                        'pb_pct_5y' => null,
                        'pe_pct_5y' => null,
                        'div_pct_5y' => null,
                    ], ['trade_date', 'ts_code']);
                    $saved++;
                }
            });
            if ($progress) {
                $progress($stock['name'] . ' 估值 ' . count($rows) . ' 日');
            }
            usleep(120000);
        }
        return ['rows' => $saved, 'failed' => $failed];
    }

    public function syncDividends(callable $progress = null): array
    {
        $stocks = $this->db->all('SELECT ts_code, name FROM stocks WHERE enabled = 1 AND is_index = 0');
        $saved = 0;
        foreach ($stocks as $stock) {
            $code = (string) $stock['ts_code'];
            $rows = $this->dividendRows(Universe::symbol($code));
            foreach ($rows as $row) {
                if (empty($row['ex_date'])) {
                    continue;
                }
                $this->db->upsert('dividend_calendar', [
                    'ts_code' => $code,
                    'year' => substr((string) $row['ex_date'], 0, 4),
                    'record_date' => $row['record_date'],
                    'ex_date' => $row['ex_date'],
                    'pay_date' => $row['pay_date'],
                    'dps' => $row['dps'],
                    'source' => 'eastmoney',
                ], ['ts_code', 'ex_date']);
                $saved++;
            }
            usleep(80000);
        }
        if ($progress) {
            $progress('分红记录 ' . $saved);
        }
        return ['rows' => $saved];
    }

    public function syncMacro(callable $progress = null): array
    {
        $start = date('Y-m-d', strtotime('-420 days'));
        $end = date('Y-m-d');
        $json = $this->http->getJson(
            'https://www.chinamoney.com.cn/ags/ms/cm-u-bk-currency/LprHis?lang=CN&startDate=' . $start . '&endDate=' . $end,
            25,
            ['Referer: https://www.chinamoney.com.cn/']
        );
        $rows = $json['records'] ?? ($json['data']['records'] ?? []);
        $saved = 0;
        if (!is_array($rows)) {
            return ['rows' => 0];
        }
        $ordered = array_reverse($rows);
        $prev = null;
        foreach ($ordered as $row) {
            if (!is_array($row)) {
                continue;
            }
            $date = $row['showDateCN'] ?? null;
            $rate = is_numeric($row['1Y'] ?? null) ? (float) $row['1Y'] : null;
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $rate === null) {
                continue;
            }
            $this->db->upsert('macro_events', [
                'event_date' => $date,
                'event_type' => 'lpr',
                'title' => 'LPR公布',
                'actual_value' => (string) $rate,
                'forecast_value' => null,
                'previous_value' => $prev === null ? null : (string) $prev,
                'source' => 'chinamoney',
                'note' => '1年期',
            ], ['event_date', 'event_type', 'title']);
            $prev = $rate;
            $saved++;
        }
        if ($progress) {
            $progress('LPR 事件 ' . $saved);
        }
        return ['rows' => $saved];
    }

    public function syncCapitalFlow(callable $progress = null): array
    {
        $north = $this->northRows();
        $bank = $this->flowRows('1.512800');
        $hs300 = $this->flowRows('1.510300');
        $sz50 = $this->flowRows('1.510050');
        $dates = array_unique(array_merge(array_keys($north), array_keys($bank), array_keys($hs300), array_keys($sz50)));
        sort($dates);
        $saved = 0;
        $historyN = [];
        $historyB = [];
        $historyE = [];
        foreach ($dates as $date) {
            $n = $north[$date] ?? null;
            $b = $bank[$date] ?? null;
            $broad = null;
            if (isset($hs300[$date]) || isset($sz50[$date])) {
                $broad = (float) ($hs300[$date] ?? 0) + (float) ($sz50[$date] ?? 0);
            }
            $historyN[] = $n;
            $historyB[] = $broad;
            $historyE[] = $b;
            $this->db->upsert('capital_flow', [
                'trade_date' => $date,
                'north_net' => $n,
                'north_sum_5d' => $this->sumLast($historyN, 5),
                'north_sum_20d' => $this->sumLast($historyN, 20),
                'broad_etf_net' => $broad,
                'broad_etf_sum_5d' => $this->sumLast($historyB, 5),
                'bank_etf_net' => $b,
                'bank_etf_sum_5d' => $this->sumLast($historyE, 5),
                'margin_bal' => null,
            ], ['trade_date']);
            $saved++;
        }
        if ($progress) {
            $progress('资金流 ' . $saved . ' 日（北向与ETF主力净流入）');
        }
        return ['rows' => $saved];
    }

    /** @return list<array{date:string,open:float,high:float,low:float,close:float,volume:int,amount:float,pct:?float,change:?float}> */
    private function kline(string $secid, int $adjust = 1, ?string $closeDate = null): array
    {
        $end = $closeDate === null ? '20500101' : str_replace('-', '', $closeDate);
        $url = 'http://push2his.eastmoney.com/api/qt/stock/kline/get?secid=' . rawurlencode($secid)
            . '&fields1=f1,f2,f3,f4,f5,f6&fields2=f51,f52,f53,f54,f55,f56,f57,f58,f59,f60,f61'
            . '&klt=101&fqt=' . $adjust . '&beg=20180101&end=' . $end . '&lmt=10000';
        $serviceUrl = $url . '&ut=fa5fd1943c7b386f172d6893dbfba10b';
        [$request, $retry] = $adjust === 0 ? [$serviceUrl, $url] : [$url, $serviceUrl];
        $timeout = $closeDate === null ? 25 : 8;
        if ($closeDate !== null) {
            $request = 'https' . substr($request, 4);
        }
        $json = $this->http->getJson($request, $timeout);
        $lines = $json['data']['klines'] ?? [];
        if (!is_array($lines) || !$lines || ($closeDate !== null && !str_starts_with((string) end($lines), $closeDate . ','))) {
            usleep(400000);
            $json = $this->http->getJson($retry, $timeout);
            $lines = $json['data']['klines'] ?? [];
        }
        if (!is_array($lines)) {
            return [];
        }
        $out = [];
        foreach ($lines as $line) {
            $parsed = $this->parseKlineLine((string) $line);
            if ($parsed) {
                $out[] = $parsed;
            }
        }
        return $out;
    }

    /** 北向净买入。公开序列在 2024-08 后停更，缺失日期不参与方向判断。 @return array<string,float> */
    private function northRows(): array
    {
        $out = [];
        for ($page = 1; $page <= 6; $page++) {
            $url = 'https://datacenter-web.eastmoney.com/api/data/v1/get?reportName=RPT_NORTH_NETBUY'
                . '&columns=TRADE_DATE,NETBUY&pageSize=500&pageNumber=' . $page
                . '&sortTypes=-1&sortColumns=TRADE_DATE&filter=(DATE_TYPE=%22d%22)&source=WEB&client=WEB';
            $json = $this->http->getJson($url);
            $rows = $json['result']['data'] ?? [];
            if (!is_array($rows) || !$rows) {
                break;
            }
            foreach ($rows as $row) {
                if (!is_array($row) || !is_numeric($row['NETBUY'] ?? null)) {
                    continue;
                }
                $date = substr((string) ($row['TRADE_DATE'] ?? ''), 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    $out[$date] = (float) $row['NETBUY'];
                }
            }
            if (count($rows) < 500) {
                break;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string,float> */
    private function flowRows(string $secid): array
    {
        $url = 'http://push2his.eastmoney.com/api/qt/stock/fflow/daykline/get?lmt=800&klt=101&secid=' . $secid
            . '&fields1=f1,f2,f3,f7&fields2=f51,f52,f53,f54,f55,f56,f57,f58,f59,f60,f61,f62,f63,f64,f65';
        $json = $this->http->getJson($url);
        $lines = $json['data']['klines'] ?? [];
        $out = [];
        if (!is_array($lines)) {
            return $out;
        }
        foreach ($lines as $line) {
            $parts = explode(',', (string) $line);
            if (count($parts) < 2 || !is_numeric($parts[1])) {
                continue;
            }
            $out[substr($parts[0], 0, 10)] = (float) $parts[1];
        }
        return $out;
    }

    /** @return list<array{date:string,pb:?float,pe:?float,div:?float}> */
    private function valuationRows(string $symbol): array
    {
        $out = [];
        for ($page = 1; $page <= 4; $page++) {
            $url = 'https://datacenter-web.eastmoney.com/api/data/v1/get?reportName=RPT_VALUEANALYSIS_DET&columns=ALL'
                . '&filter=(SECURITY_CODE%3D%22' . $symbol . '%22)&pageNumber=' . $page
                . '&pageSize=500&sortTypes=-1&sortColumns=TRADE_DATE&source=WEB&client=WEB';
            $json = $this->http->getJson($url);
            $rows = $json['result']['data'] ?? [];
            if (!is_array($rows) || !$rows) {
                break;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $date = $this->dateOf($row);
                if (!$date) {
                    continue;
                }
                $out[$date] = [
                    'date' => $date,
                    'pb' => $this->firstNumber($row, ['PB_MRQ', 'PB', 'PB_NEW']),
                    'pe' => $this->firstNumber($row, ['PE_TTM', 'PE', 'PE_LAR']),
                    'div' => $this->firstNumber($row, ['DIVIDEND_YIELD', 'DV_TTM', 'DIVIDENDRATE', 'ZXGXL']),
                ];
            }
            if (count($rows) < 500) {
                break;
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** @return list<array{ex_date:?string,record_date:?string,pay_date:?string,dps:?float}> */
    private function dividendRows(string $symbol): array
    {
        $url = 'https://datacenter-web.eastmoney.com/api/data/v1/get?reportName=RPT_SHAREBONUS_DET&columns=ALL'
            . '&filter=(SECURITY_CODE%3D%22' . $symbol . '%22)&pageNumber=1&pageSize=30'
            . '&sortTypes=-1&sortColumns=EX_DIVIDEND_DATE&source=WEB&client=WEB';
        $json = $this->http->getJson($url);
        $rows = $json['result']['data'] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $dps = $this->firstNumber($row, ['PRETAX_BONUS_RMB', 'BONUS_RATIO', 'CASH_DIVIDEND']);
            $profile = (string) ($row['IMPL_PLAN_PROFILE'] ?? '');
            if ($dps !== null && (str_contains($profile, '10派') || $dps >= 1)) {
                $dps = $dps / 10;
            }
            $out[] = [
                'ex_date' => $this->dateField($row, ['EX_DIVIDEND_DATE', 'EX_DATE']),
                'record_date' => $this->dateField($row, ['EQUITY_RECORD_DATE', 'RECORD_DATE']),
                'pay_date' => $this->dateField($row, ['BONUS_OTC_DATE', 'PAY_DATE', 'DIVIDENT_DATE']),
                'dps' => $dps,
            ];
        }
        return $out;
    }

    /** @return array{date:string,open:float,high:float,low:float,close:float,volume:int,amount:float,pct:?float,change:?float}|null */
    private function parseKlineLine(string $line): ?array
    {
        $p = explode(',', $line);
        if (count($p) < 7) {
            return null;
        }
        $date = substr($p[0], 0, 10);
        $open = (float) $p[1];
        $close = (float) $p[2];
        $high = (float) $p[3];
        $low = (float) $p[4];
        if ($high < $low) {
            [$high, $low] = [$low, $high];
        }
        $upper = max($open, $close, $high, $low);
        $lower = min($open, $close, $high, $low);
        if ($close > $upper || $close < $lower || $open > $upper || $open < $lower) {
            $open = (float) $p[1];
            $high = (float) $p[2];
            $low = (float) $p[3];
            $close = (float) $p[4];
        }
        if ($high < $low || $close <= 0) {
            return null;
        }
        return [
            'date' => $date,
            'open' => round($open, 4),
            'high' => round(max($high, $open, $close), 4),
            'low' => round(min($low, $open, $close), 4),
            'close' => round($close, 4),
            'volume' => (int) round((float) $p[5]),
            'amount' => isset($p[6]) ? (float) $p[6] : 0.0,
            'pct' => isset($p[8]) && is_numeric($p[8]) ? (float) $p[8] : null,
            'change' => isset($p[9]) && is_numeric($p[9]) ? (float) $p[9] : null,
        ];
    }

    /** @param list<float|null> $values */
    private function sumLast(array $values, int $n): ?float
    {
        if (count($values) < $n) {
            return null;
        }
        $slice = array_slice($values, -$n);
        if (in_array(null, $slice, true)) {
            return null;
        }
        return array_sum($slice);
    }

    private function dateOf(array $row): ?string
    {
        return $this->dateField($row, ['TRADE_DATE', 'REPORT_DATE', 'DATE']);
    }

    /** @param list<string> $keys */
    private function dateField(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            foreach ($row as $name => $value) {
                if (strcasecmp((string) $name, $key) !== 0 || $value === null || $value === '') {
                    continue;
                }
                $text = substr((string) $value, 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
                    return $text;
                }
            }
        }
        return null;
    }

    /** @param list<string> $keys */
    private function firstNumber(array $row, array $keys): ?float
    {
        foreach ($keys as $key) {
            foreach ($row as $name => $value) {
                if (strcasecmp((string) $name, $key) === 0 && is_numeric($value)) {
                    return (float) $value;
                }
            }
        }
        return null;
    }
}
