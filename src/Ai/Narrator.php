<?php
declare(strict_types=1);

namespace Bank\Ai;

use Bank\Data\Http;
use Bank\Db;
use Bank\Settings;

final class Narrator
{
    public function __construct(private Db $db, private Settings $settings, private Http $http = new Http())
    {
    }

    public function narrateSignals(string $date): int
    {
        $rows = $this->db->all(
            'SELECT s.*, st.name FROM signals s JOIN stocks st ON st.ts_code = s.ts_code WHERE s.trade_date = :d',
            ['d' => $date]
        );
        $count = 0;
        foreach ($rows as $row) {
            $ref = $row['ts_code'] . '|' . $row['trade_date'] . '|' . $row['direction'];
            $context = [
                'name' => $row['name'],
                'ts_code' => $row['ts_code'],
                'date' => $row['trade_date'],
                'direction' => direction_label((string) $row['direction']),
                'score' => (int) $row['quality_score'],
                'grade' => $row['grade'],
                'price' => $row['trigger_price'],
                'pb_pct' => $row['pb_pct'],
                'reasons' => json_arr($row['reasons_json'] ?? '[]'),
                'annotations' => $row['annotations'],
                'levels' => json_arr($row['levels_json'] ?? '[]'),
            ];
            $result = $this->explain($context, '请解释这条银行股条件触发记录。输出 json，样例：{"summary":"...","key_points":["..."]}');
            $summary = (string) ($result['data']['summary'] ?? '');
            $this->db->upsert('deepseek_narratives', [
                'kind' => 'signal',
                'ref_key' => $ref,
                'trade_date' => $date,
                'content_json' => json_encode($result['data'], JSON_UNESCAPED_UNICODE),
                'source' => $result['source'],
                'created_at' => date('Y-m-d H:i:s'),
            ], ['ref_key']);
            if ($summary !== '') {
                $this->db->exec('UPDATE signals SET narrative = :n WHERE id = :id', ['n' => $summary, 'id' => $row['id']]);
            }
            $count++;
        }
        return $count;
    }

    public function dailySummary(string $date): array
    {
        $sector = $this->db->one('SELECT * FROM sector_status WHERE trade_date = :d', ['d' => $date]);
        $flow = $this->db->one('SELECT * FROM capital_flow WHERE trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['d' => $date]);
        $events = $this->db->all(
            'SELECT event_date, event_type, title, actual_value FROM macro_events WHERE event_date BETWEEN :a AND :b ORDER BY event_date',
            ['a' => $date, 'b' => date('Y-m-d', strtotime($date . ' +7 days'))]
        );
        $counts = $this->db->one(
            "SELECT
                SUM(CASE WHEN grade IN ('strong','executable') THEN 1 ELSE 0 END) AS executable,
                SUM(CASE WHEN grade = 'observe' THEN 1 ELSE 0 END) AS observe
             FROM signals WHERE trade_date = :d",
            ['d' => $date]
        );
        $context = [
            'date' => $date,
            'sector_regime' => regime_label($sector['regime'] ?? null),
            'sector_close' => $sector['close'] ?? null,
            'north_5d' => $flow['north_sum_5d'] ?? null,
            'bank_etf_5d' => $flow['bank_etf_sum_5d'] ?? null,
            'executable' => (int) ($counts['executable'] ?? 0),
            'observe' => (int) ($counts['observe'] ?? 0),
            'upcoming_events' => $events,
        ];
        $result = $this->explain($context, '请根据银行板块状态写一段每日研究摘要。输出 json，样例：{"summary":"...","key_points":["..."]}');
        $this->db->upsert('deepseek_narratives', [
            'kind' => 'daily',
            'ref_key' => 'daily|' . $date,
            'trade_date' => $date,
            'content_json' => json_encode($result['data'], JSON_UNESCAPED_UNICODE),
            'source' => $result['source'],
            'created_at' => date('Y-m-d H:i:s'),
        ], ['ref_key']);
        return $result['data'];
    }

    /** @return array{ok:bool,message:string} */
    public function testConnection(): array
    {
        $key = trim((string) $this->settings->get('deepseek.key', ''));
        if ($key === '') {
            return ['ok' => false, 'message' => '请先保存 DeepSeek API Key'];
        }
        $status = null;
        $response = $this->requestCompletion($key, [
            'messages' => [['role' => 'user', 'content' => '只回复 OK。']],
            'max_tokens' => 64,
        ], 15, $status);
        $message = $response['choices'][0]['message'] ?? null;
        if ($status === 200 && is_array($message)) {
            foreach (['content', 'reasoning_content'] as $field) {
                if (is_string($message[$field] ?? null) && trim($message[$field]) !== '') {
                    return ['ok' => true, 'message' => 'DeepSeek 接口调用成功'];
                }
            }
        }
        return ['ok' => false, 'message' => match ($status) {
            null => 'DeepSeek 接口无响应，请检查服务器网络',
            400, 404, 422 => 'DeepSeek 拒绝请求，请检查模型名称和接口权限',
            401, 403 => 'DeepSeek 认证失败，请检查 API Key 和权限',
            402 => 'DeepSeek 账户余额不足',
            429 => 'DeepSeek 请求频率受限，请稍后重试',
            200 => 'DeepSeek 接口已响应，但未返回模型内容',
            default => 'DeepSeek 接口调用失败（HTTP ' . $status . '）',
        }];
    }

    /** @param array<string,mixed> $context @return array{source:string,data:array<string,mixed>} */
    private function explain(array $context, string $instruction): array
    {
        $template = $this->template($context);
        $key = trim((string) $this->settings->get('deepseek.key', ''));
        if (!$this->settings->enabled('deepseek.enabled', false) || $key === '') {
            return ['source' => 'template', 'data' => $template];
        }
        $content = $this->callModel($key, $instruction, $context);
        if ($content === null) {
            $content = $this->callModel($key, '用更短的 json 回答。样例：{"summary":"...","key_points":[]}', $context);
        }
        if ($content === null || trim((string) ($content['summary'] ?? '')) === '') {
            return ['source' => 'template', 'data' => $template];
        }
        return ['source' => 'deepseek', 'data' => $content];
    }

    /** @param array<string,mixed> $context @return array<string,mixed>|null */
    private function callModel(string $key, string $instruction, array $context): ?array
    {
        $payload = [
            'messages' => [
                ['role' => 'system', 'content' => '你是量化研究助手。只解释给定的结构化数据，不新增价格、仓位或方向。必须输出 json。' . $instruction],
                ['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_UNICODE)],
            ],
            'response_format' => ['type' => 'json_object'],
            'max_tokens' => 800,
        ];
        $json = $this->requestCompletion($key, $payload);
        $content = $json['choices'][0]['message']['content'] ?? '';
        if (!is_string($content) || trim($content) === '' || trim($content) === '{}') {
            return null;
        }
        $decoded = json_decode($content, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function requestCompletion(string $key, array $payload, int $timeout = 30, ?int &$status = null): ?array
    {
        return $this->http->postJson(
            'https://api.deepseek.com/chat/completions',
            ['model' => (string) $this->settings->get('deepseek.model', 'deepseek-chat')] + $payload,
            $timeout,
            ['Authorization: Bearer ' . $key],
            $status
        );
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private function template(array $context): array
    {
        if (isset($context['direction'])) {
            $summary = $context['name'] . '于' . $context['date'] . '触发' . $context['direction']
                . '（质量分' . $context['score'] . '）。';
            if ($context['pb_pct'] !== null && $context['pb_pct'] !== '') {
                $summary .= 'PB近5年分位' . n((float) $context['pb_pct'], 1) . '%。';
            }
            $reasons = $context['reasons'] ?? [];
            if ($reasons) {
                $summary .= '触发条件：' . implode('，', $reasons) . '。';
            }
            $summary .= '价格带为历史波动结构的参考区间。以上内容由本地模板生成。';
            return ['summary' => $summary, 'key_points' => array_values($reasons)];
        }
        $summary = $context['date'] . ' 银行板块状态：' . ($context['sector_regime'] ?? '未知')
            . '。可执行条件 ' . (int) ($context['executable'] ?? 0) . ' 条，观察 ' . (int) ($context['observe'] ?? 0) . ' 条。';
        if ($context['north_5d'] !== null) {
            $summary .= '北向5日合计 ' . n((float) $context['north_5d'], 0) . '。';
        }
        if ($context['bank_etf_5d'] !== null) {
            $summary .= '银行ETF 5日主力净流入合计 ' . n((float) $context['bank_etf_5d'], 0) . '。';
        }
        $summary .= '本地模板摘要，仅供研究记录。';
        return ['summary' => $summary, 'key_points' => []];
    }
}
