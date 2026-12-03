<?php
declare(strict_types=1);

namespace Bank\Push;

use Bank\Db;
use Bank\Settings;

final class DailyMessage
{
    public const DISCLAIMER = '免责：信号基于历史统计计算，描述的是条件触发与指标状态变化，不构成投资建议，据此操作风险自负。';

    public function __construct(private Db $db, private Settings $settings)
    {
    }

    /** @return array{title:string,lines:list<string>}|null */
    public function build(string $date, string $channel): ?array
    {
        $pushExec = $this->settings->enabled($channel . '.push_executable', true);
        $pushObs = $this->settings->enabled($channel . '.push_observe', false);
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
        if ($this->settings->enabled($channel . '.push_daily', true)) {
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
        if ($this->settings->enabled($channel . '.push_risk', true)) {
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
        $lines[] = self::DISCLAIMER;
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
