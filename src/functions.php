<?php
declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function n(?float $value, int $digits = 2): string
{
    if ($value === null || is_nan($value)) {
        return '—';
    }
    return number_format($value, $digits, '.', '');
}

function pct(?float $value, int $digits = 2, bool $signed = false): string
{
    if ($value === null || is_nan($value)) {
        return '—';
    }
    $text = number_format($value, $digits, '.', '');
    if ($signed && $value > 0) {
        $text = '+' . $text;
    }
    return $text . '%';
}

function num_or_null(mixed $value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_numeric($value)) {
        return null;
    }
    return (float) $value;
}

function cls_chg(?float $value): string
{
    if ($value === null || abs($value) < 0.0000001) {
        return 'flat';
    }
    return $value > 0 ? 'up' : 'down';
}

function grade_label(?string $grade, ?int $score = null): string
{
    $map = [
        'strong' => '★★★ 强信号',
        'executable' => '★★ 可执行',
        'observe' => '★ 观察',
    ];
    $text = $map[$grade ?? ''] ?? '—';
    if ($score !== null && $grade) {
        $text .= ' · ' . $score;
    }
    return $text;
}

function direction_label(?string $direction): string
{
    return match ($direction) {
        'buy' => '买入信号',
        'sell' => '卖出信号',
        'stop' => '止损信号',
        'alert' => '风控提示',
        default => '—',
    };
}

function regime_label(?string $regime): string
{
    return match ($regime) {
        'tailwind' => '顺风',
        'headwind' => '逆风',
        'neutral' => '中性',
        default => '未知',
    };
}

function status_label(?string $status): string
{
    return match ($status) {
        'pending' => '待执行',
        'executed' => '已执行',
        'expired' => '已过期',
        'open' => '持仓中',
        'closed' => '已平仓',
        default => $status ? (string) $status : '—',
    };
}

function board_label(?string $board): string
{
    return $board ?: '—';
}

function json_arr(mixed $value): array
{
    if (is_array($value)) {
        return $value;
    }
    if (!is_string($value) || trim($value) === '') {
        return [];
    }
    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : [];
}

function stars(array $components): string
{
    $keys = ['sector' => '板块', 'weekly' => '周线', 'daily' => '日线'];
    $html = '';
    foreach ($keys as $key => $label) {
        $on = !empty($components[$key]);
        $html .= '<span class="star ' . ($on ? 'on' : 'off') . '" title="' . e($label) . ($on ? '满足' : '不满足') . '">★</span>';
    }
    return $html;
}

function flash_set(string $message, string $type = 'ok'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function flash_get(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function app_config(): array
{
    static $config;
    if ($config === null) {
        $path = dirname(__DIR__) . '/config/config.php';
        $config = is_file($path) ? require $path : [];
    }
    return $config;
}

function root_path(): string
{
    return dirname(__DIR__);
}
