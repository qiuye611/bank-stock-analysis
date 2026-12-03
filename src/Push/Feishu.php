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
        $payload = (new DailyMessage($this->db, $this->settings))->build($date, 'feishu');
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
}
