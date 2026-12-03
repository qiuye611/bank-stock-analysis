<?php
declare(strict_types=1);

namespace Bank\Data;

use Bank\Db;

/** 仅在设置了 Token 时使用。估值与分红优先走 daily_basic / dividend。 */
final class Tushare
{
    public function __construct(private Db $db, private string $token, private Http $http = new Http())
    {
    }

    public function syncValuation(callable $progress = null): int
    {
        if ($this->token === '') {
            return 0;
        }
        $stocks = $this->db->all('SELECT ts_code, name FROM stocks WHERE enabled = 1 AND is_index = 0');
        $saved = 0;
        foreach ($stocks as $stock) {
            $json = $this->call('daily_basic', [
                'ts_code' => $stock['ts_code'],
                'start_date' => '20180101',
            ], 'ts_code,trade_date,pb,pe_ttm,dv_ttm');
            $rows = $this->items($json);
            $this->db->transaction(function () use ($rows, $stock, &$saved): void {
                foreach ($rows as $row) {
                    $date = $this->ymd((string) ($row['trade_date'] ?? ''));
                    if (!$date) {
                        continue;
                    }
                    $this->db->upsert('valuation', [
                        'trade_date' => $date,
                        'ts_code' => $stock['ts_code'],
                        'pb' => is_numeric($row['pb'] ?? null) ? (float) $row['pb'] : null,
                        'pe_ttm' => is_numeric($row['pe_ttm'] ?? null) ? (float) $row['pe_ttm'] : null,
                        'div_yield' => is_numeric($row['dv_ttm'] ?? null) ? (float) $row['dv_ttm'] : null,
                        'pb_pct_5y' => null,
                        'pe_pct_5y' => null,
                        'div_pct_5y' => null,
                    ], ['trade_date', 'ts_code']);
                    $saved++;
                }
            });
            if ($progress) {
                $progress($stock['name'] . ' Tushare估值 ' . count($rows));
            }
            usleep(150000);
        }
        return $saved;
    }

    public function syncDividends(): int
    {
        if ($this->token === '') {
            return 0;
        }
        $stocks = $this->db->all('SELECT ts_code FROM stocks WHERE enabled = 1 AND is_index = 0');
        $saved = 0;
        foreach ($stocks as $stock) {
            $json = $this->call('dividend', ['ts_code' => $stock['ts_code']], 'ts_code,end_date,cash_div,cash_div_tax,record_date,ex_date,pay_date,div_proc');
            foreach ($this->items($json) as $row) {
                $ex = $this->ymd((string) ($row['ex_date'] ?? ''));
                if (!$ex) {
                    continue;
                }
                $dps = is_numeric($row['cash_div_tax'] ?? null) ? (float) $row['cash_div_tax'] : (is_numeric($row['cash_div'] ?? null) ? (float) $row['cash_div'] : null);
                $this->db->upsert('dividend_calendar', [
                    'ts_code' => $stock['ts_code'],
                    'year' => substr($ex, 0, 4),
                    'record_date' => $this->ymd((string) ($row['record_date'] ?? '')),
                    'ex_date' => $ex,
                    'pay_date' => $this->ymd((string) ($row['pay_date'] ?? '')),
                    'dps' => $dps,
                    'source' => 'tushare',
                ], ['ts_code', 'ex_date']);
                $saved++;
            }
            usleep(120000);
        }
        return $saved;
    }

    private function call(string $api, array $params, string $fields): ?array
    {
        return $this->http->postJson('https://api.tushare.pro', [
            'api_name' => $api,
            'token' => $this->token,
            'params' => $params,
            'fields' => $fields,
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function items(?array $json): array
    {
        $fields = $json['data']['fields'] ?? null;
        $items = $json['data']['items'] ?? null;
        if (!is_array($fields) || !is_array($items)) {
            return [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [];
            foreach ($fields as $i => $field) {
                $row[(string) $field] = $item[$i] ?? null;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function ymd(string $value): ?string
    {
        $value = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($value) < 8) {
            return null;
        }
        return substr($value, 0, 4) . '-' . substr($value, 4, 2) . '-' . substr($value, 6, 2);
    }
}
