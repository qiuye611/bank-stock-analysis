<?php
declare(strict_types=1);

namespace Bank\Push;

use Bank\Data\Http;
use Bank\Db;
use Bank\Settings;

final class DingTalk
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private Db $db, private Settings $settings, private Http $http = new Http())
    {
    }

    public static function validWebhook(string $webhook): bool
    {
        return preg_match('~\Ahttps://oapi\.dingtalk\.com/robot/send\?access_token=[A-Za-z0-9_-]+\z~', $webhook) === 1;
    }

    public static function sign(string $secret, int $timestamp): string
    {
        return base64_encode(hash_hmac('sha256', $timestamp . "\n" . $secret, $secret, true));
    }

    /** @return array{sent:int,failed:int,error?:string} */
    public function publish(string $date): array
    {
        $report = ['sent' => 0, 'failed' => 0];
        if (!$this->settings->enabled('dingtalk.enabled')) {
            return $report;
        }

        $task = $this->db->one('SELECT * FROM dingtalk_push_tasks WHERE trade_date = :date', ['date' => $date]);
        if ($task === null) {
            $message = (new DailyMessage($this->db, $this->settings))->build($date, 'dingtalk');
            if ($message === null) {
                return $report;
            }
            $this->db->insertIgnore('dingtalk_push_tasks', [
                'trade_date' => $date,
                'payload' => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'next_retry_at' => date('Y-m-d H:i:s'),
            ]);
            $task = $this->db->one('SELECT * FROM dingtalk_push_tasks WHERE trade_date = :date', ['date' => $date]);
        }

        $now = date('Y-m-d H:i:s');
        if ($task === null || $task['status'] !== 'pending' || $task['next_retry_at'] > $now) {
            return $report;
        }
        $attempts = (int) $task['attempts'];
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->db->exec(
                "UPDATE dingtalk_push_tasks SET status = 'failed', last_error = '发送未完成' WHERE trade_date = :date AND status = 'pending' AND attempts = :attempts",
                ['date' => $date, 'attempts' => $attempts]
            );
            return ['sent' => 0, 'failed' => 1, 'error' => '发送未完成'];
        }

        // Claim the attempt before contacting the robot so overlapping jobs share one delivery.
        $claimed = $this->db->exec(
            "UPDATE dingtalk_push_tasks SET attempts = attempts + 1, next_retry_at = :retry
             WHERE trade_date = :date AND status = 'pending' AND attempts = :attempts AND next_retry_at <= :now",
            ['retry' => date('Y-m-d H:i:s', time() + 420), 'date' => $date, 'attempts' => $attempts, 'now' => $now]
        );
        if (!$claimed) {
            return $report;
        }

        $message = json_decode((string) $task['payload'], true);
        $result = is_array($message) ? $this->post($message) : ['ok' => false, 'error' => '消息无法解析'];
        $status = $result['ok'] ? 'sent' : ($attempts + 1 >= self::MAX_ATTEMPTS ? 'failed' : 'pending');
        $this->db->exec(
            'UPDATE dingtalk_push_tasks SET status = :status, last_error = :error, sent_at = :sent
             WHERE trade_date = :date AND attempts = :attempts AND status = :pending',
            [
                'status' => $status, 'error' => $result['error'], 'sent' => $result['ok'] ? date('Y-m-d H:i:s') : null,
                'date' => $date, 'attempts' => $attempts + 1, 'pending' => 'pending',
            ]
        );
        return $result['ok'] ? ['sent' => 1, 'failed' => 0] : ['sent' => 0, 'failed' => 1, 'error' => $result['error']];
    }

    /** @return array{ok:bool,error:?string} */
    public function sendTest(): array
    {
        return $this->post([
            'title' => '银行股波段研究 · 测试消息',
            'lines' => ['钉钉机器人连接测试。', DailyMessage::DISCLAIMER],
        ]);
    }

    /** @param array{title:string,lines:list<string>} $message @return array{ok:bool,error:?string} */
    private function post(array $message): array
    {
        $webhook = trim((string) $this->settings->get('dingtalk.webhook'));
        if (!self::validWebhook($webhook)) {
            return ['ok' => false, 'error' => '请先保存有效的钉钉 Webhook'];
        }
        $secret = trim((string) $this->settings->get('dingtalk.secret'));
        if ($secret !== '') {
            $timestamp = (int) floor(microtime(true) * 1000);
            $webhook .= '&' . http_build_query([
                'timestamp' => $timestamp,
                'sign' => self::sign($secret, $timestamp),
            ], '', '&', PHP_QUERY_RFC3986);
        }

        $text = '### ' . $message['title'] . "\n\n" . implode("\n\n", $message['lines']);
        if (strlen($text) > 12000) {
            $footer = "\n\n（消息过长，已截断）\n\n" . DailyMessage::DISCLAIMER;
            $text = mb_strcut($text, 0, 12000 - strlen($footer), 'UTF-8') . $footer;
        }
        $response = $this->http->postJson($webhook, [
            'msgtype' => 'markdown',
            'markdown' => ['title' => $message['title'], 'text' => $text],
        ], 15);
        if ($response === null) {
            return ['ok' => false, 'error' => '钉钉 Webhook 无响应'];
        }
        $code = filter_var($response['errcode'] ?? null, FILTER_VALIDATE_INT);
        if ($code === 0) {
            return ['ok' => true, 'error' => null];
        }
        $error = match ($code) {
            false => '钉钉返回了无法识别的响应',
            310000 => '钉钉拒绝请求（310000），请检查加签密钥、关键词或 IP 白名单',
            default => '钉钉拒绝请求（错误码 ' . $code . '）',
        };
        return ['ok' => false, 'error' => $error];
    }
}
