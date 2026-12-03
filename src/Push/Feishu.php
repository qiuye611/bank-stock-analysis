<?php
declare(strict_types=1);

namespace Bank\Push;

use Bank\Data\Http;
use Bank\Db;
use Bank\Settings;

final class Feishu
{
    public function __construct(private Db $db, private Settings $settings, private Http $http = new Http())
    {
    }

    /** 官方算法：HMAC 的 key 为 timestamp + "\\n" + secret，消息体为空。 */
    public static function sign(string $secret, int $timestamp): string
    {
        $stringToSign = $timestamp . "\n" . $secret;
        return base64_encode(hash_hmac('sha256', '', $stringToSign, true));
    }

    public function enqueueDaily(string $date): ?int
    {
        if (!$this->settings->enabled('feishu.push_executable', true)
            && !$this->settings->enabled('feishu.push_daily', true)
            && !$this->settings->enabled('feishu.push_risk', true)
            && !$this->settings->enabled('feishu.push_observe', false)) {
            return null;
        }
        $payload = $this->buildPayload($date);
        if ($payload === null) {
            return null;
        }
        $this->db->exec(
            'INSERT INTO feishu_push_tasks (msg_type, payload, status, attempts, max_attempts, next_retry_at, created_at)
             VALUES (:t, :p, :s, 0, 3, :n, :c)',
            [
                't' => 'post',
                'p' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                's' => 'pending',
                'n' => date('Y-m-d H:i:s'),
                'c' => date('Y-m-d H:i:s'),
            ]
        );
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function sendPending(): array
    {
        $now = date('Y-m-d H:i:s');
        $tasks = $this->db->all(
            "SELECT * FROM feishu_push_tasks WHERE status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= :now) ORDER BY id",
            ['now' => $now]
        );
        $sent = 0;
        $failed = 0;
        foreach ($tasks as $task) {
            $result = $this->deliver($task);
            if ($result['ok']) {
                $sent++;
            } else {
                $failed++;
            }
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    public function sendTest(): array
    {
        $payload = [
            'title' => '银行股波段研究 · 测试消息',
            'lines' => [
                '这是一条连通性测试，不包含买卖条件。',
                '若能看到本条，说明 Webhook 与签名配置可用。',
                '免责：研究工具输出不构成投资建议。',
            ],
        ];
        return $this->post($payload);
    }

    /** @param array<string,mixed> $task @return array{ok:bool,error:?string} */
    private function deliver(array $task): array
    {
        $payload = json_decode((string) $task['payload'], true);
        if (!is_array($payload)) {
            $this->mark($task, false, 'payload 无法解析');
            return ['ok' => false, 'error' => 'payload'];
        }
        $result = $this->post($payload);
        $this->mark($task, $result['ok'], $result['error'] ?? null);
        return $result;
    }

    /** @param array<string,mixed> $payload @return array{ok:bool,error:?string} */
    private function post(array $payload): array
    {
        $webhook = trim((string) $this->settings->get('feishu.webhook', ''));
        if ($webhook === '') {
            return ['ok' => false, 'error' => '未配置飞书 Webhook'];
        }
        $body = [
            'msg_type' => 'post',
            'content' => [
                'post' => [
                    'zh_cn' => [
                        'title' => (string) ($payload['title'] ?? '银行股波段信号'),
                        'content' => array_map(
                            static fn (string $line): array => [['tag' => 'text', 'text' => $line]],
                            $payload['lines'] ?? []
                        ),
                    ],
                ],
            ],
        ];
        $secret = trim((string) $this->settings->get('feishu.secret', ''));
        if ($secret !== '') {
            $ts = time();
            $body['timestamp'] = (string) $ts;
            $body['sign'] = self::sign($secret, $ts);
        }
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return ['ok' => false, 'error' => '消息编码失败'];
        }
        if (strlen($encoded) > 19000) {
            $body['content']['post']['zh_cn']['content'] = array_slice($body['content']['post']['zh_cn']['content'], 0, 40);
            $body['content']['post']['zh_cn']['content'][] = [['tag' => 'text', 'text' => '（消息过长，已截断）']];
            $encoded = json_encode($body, JSON_UNESCAPED_UNICODE) ?: $encoded;
        }
        $json = $this->http->postJson($webhook, json_decode($encoded, true) ?: $body);
        if (!$json) {
            return ['ok' => false, 'error' => 'Webhook 无响应'];
        }
        $code = $json['code'] ?? $json['StatusCode'] ?? null;
        if ((int) $code === 0) {
            return ['ok' => true, 'error' => null];
        }
        return ['ok' => false, 'error' => (string) ($json['msg'] ?? $json['StatusMessage'] ?? json_encode($json, JSON_UNESCAPED_UNICODE))];
    }

    /** @param array<string,mixed> $task */
    private function mark(array $task, bool $ok, ?string $error): void
    {
        $attempts = (int) $task['attempts'] + 1;
        if ($ok) {
            $this->db->exec(
                'UPDATE feishu_push_tasks SET status = :s, attempts = :a, sent_at = :t, last_error = NULL WHERE id = :id',
                ['s' => 'sent', 'a' => $attempts, 't' => date('Y-m-d H:i:s'), 'id' => $task['id']]
            );
            return;
        }
        $max = (int) ($task['max_attempts'] ?? 3);
        $status = $attempts >= $max ? 'failed' : 'pending';
        $next = date('Y-m-d H:i:s', time() + 420);
        $this->db->exec(
            'UPDATE feishu_push_tasks SET status = :s, attempts = :a, next_retry_at = :n, last_error = :e WHERE id = :id',
            ['s' => $status, 'a' => $attempts, 'n' => $next, 'e' => $error, 'id' => $task['id']]
        );
    }

    /** @return array{title:string,lines:list<string>}|null */
    private function buildPayload(string $date): ?array
    {
        $pushExec = $this->settings->enabled('feishu.push_executable', true);
        $pushObs = $this->settings->enabled('feishu.push_observe', false);
        $grades = [];
        if ($pushExec) {
            $grades[] = "'strong'";
            $grades[] = "'executable'";
        }
        if ($pushObs) {
            $grades[] = "'observe'";
        }
        $signals = [];
        if ($grades) {
            $signals = $this->db->all(
                'SELECT s.*, st.name FROM signals s JOIN stocks st ON st.ts_code = s.ts_code
                 WHERE s.trade_date = :d AND s.grade IN (' . implode(',', $grades) . ')
                 ORDER BY s.quality_score DESC, s.ts_code',
                ['d' => $date]
            );
        }
        $lines = [];
        $title = '银行股波段信号 · ' . $date;
        if ($signals && $pushExec) {
            $title = '【银行股波段信号 · 可执行】 ' . $date;
        }
        foreach ($signals as $signal) {
            $lines = array_merge($lines, $this->signalLines($signal));
            $lines[] = ' ';
        }
        if ($this->settings->enabled('feishu.push_daily', true)) {
            $summary = $this->db->one(
                "SELECT content_json FROM deepseek_narratives WHERE kind = 'daily' AND trade_date = :d ORDER BY id DESC LIMIT 1",
                ['d' => $date]
            );
            $text = '';
            if ($summary) {
                $decoded = json_decode((string) $summary['content_json'], true);
                $text = is_array($decoded) ? (string) ($decoded['summary'] ?? '') : '';
            }
            if ($text !== '') {
                $lines[] = '每日摘要：' . $text;
            }
        }
        if ($this->settings->enabled('feishu.push_risk', true)) {
            $risk = $this->db->one(
                "SELECT detail FROM operation_logs WHERE category = 'risk' AND action = 'portfolio' AND created_at >= :d ORDER BY id DESC LIMIT 1",
                ['d' => $date . ' 00:00:00']
            );
            if ($risk && str_contains((string) $risk['detail'], '预警')) {
                $lines[] = '组合风控：' . $risk['detail'];
            }
        }
        if (!$lines) {
            return null;
        }
        $lines[] = '免责：信号基于历史统计计算，描述的是条件触发与指标状态变化，不构成投资建议，据此操作风险自负。';
        return ['title' => $title, 'lines' => $lines];
    }

    /** @param array<string,mixed> $signal @return list<string> */
    private function signalLines(array $signal): array
    {
        $reasons = json_arr($signal['reasons_json'] ?? '[]');
        $levels = json_arr($signal['levels_json'] ?? '[]');
        $dir = direction_label((string) $signal['direction']);
        $lines = [
            $signal['name'] . '（' . $signal['ts_code'] . '） ' . $dir . '（quality_score=' . $signal['quality_score'] . '）',
            '触发价：' . n((float) $signal['trigger_price']) . '  触发时间：' . $signal['trade_date'] . ' 15:00',
            '共振依据：' . ($reasons ? implode(' + ', $reasons) : '—'),
            '估值：PB分位 ' . ($signal['pb_pct'] === null ? '缺失' : n((float) $signal['pb_pct'], 1) . '%'),
        ];
        if ($signal['direction'] === 'buy') {
            $lines[] = '建议仓位：' . ($signal['position_pct'] === null ? '—' : n((float) $signal['position_pct'], 1) . '%')
                . '（半凯利+ATR修正，研究参考）';
            $lines[] = '建议止损参考：' . n(num_or_null($signal['stop_price']));
        }
        if ($levels) {
            $lines[] = '七级价格带（历史波动结构参考区间）：强压力 ' . n(num_or_null($levels['strong_resistance'] ?? null))
                . ' | 弱压力 ' . n(num_or_null($levels['weak_resistance'] ?? null))
                . ' | 分水岭 ' . n(num_or_null($levels['pivot'] ?? null));
            $lines[] = '弱支撑 ' . n(num_or_null($levels['weak_support'] ?? null))
                . ' | 强支撑 ' . n(num_or_null($levels['strong_support'] ?? null))
                . ' | 止盈参考 ' . n(num_or_null($levels['take_profit'] ?? null))
                . ' | 止损参考 ' . n(num_or_null($levels['stop_loss'] ?? null));
        }
        if (!empty($signal['annotations'])) {
            $lines[] = '备注：' . $signal['annotations'];
        }
        if (!empty($signal['narrative'])) {
            $lines[] = 'AI解读：' . $signal['narrative'];
        }
        return $lines;
    }
}
