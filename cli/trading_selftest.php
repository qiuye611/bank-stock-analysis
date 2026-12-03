<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Bank\Db;
use Bank\Schema;
use Bank\Settings;
use Bank\Trading\Desk;
use Bank\Trading\Ledger;
use Bank\Trading\Setups;

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo 'PASS ' . $label . PHP_EOL;
}

function reject(callable $action, string $reason): bool
{
    try {
        $action();
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $reason);
    }
    return false;
}

$db = new Db(new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]), 'sqlite');
$schema = new Schema($db);
$schema->migrate();
$schema->migrate();
$ledger = new Ledger($db);
$code = '601398.SH';
$fill = static fn (string $date, string $side, int $shares, float $price, float $fees, int $id): array => [
    'trade_date' => $date, 'side' => $side, 'shares' => $shares, 'price' => $price,
    'fees' => $fees, 'request_key' => str_pad((string) $id, 32, '0'),
];
$buy = $fill('2025-01-06', 'buy', 600, 10, 6, 1);
$ledger->record($code, $buy);
$ledger->record($code, $buy);
check($ledger->book('2025-01-06')['positions'][$code]['shares'] === 600, '重复提交只保存一次成交');
check(reject(static fn () => $ledger->record($code, $fill('2025-01-06', 'sell', 100, 11, 1, 2)), 'T+1'), '当天买入不可卖');
$ledger->record($code, $fill('2025-01-07', 'buy', 400, 11, 4, 3));
check(reject(static fn () => $ledger->record($code, $fill('2025-01-07', 'sell', 700, 12, 7, 4)), 'T+1'), '隔日可卖股数不含当天增仓');
$ledger->record($code, $fill('2025-01-07', 'sell', 300, 12, 3, 5));
$ledger->record($code, $fill('2025-01-08', 'sell', 500, 12, 5, 6));
$book = $ledger->book('2025-01-08');
check($book['positions'][$code]['shares'] === 200 && $book['positions'][$code]['sellable'] === 200
    && abs($book['positions'][$code]['basis'] - 2202) < 1e-8 && abs($book['realized'] - 1384) < 1e-8, '分批减仓按 FIFO 及实录费用结算');
check($db->value('SELECT COUNT(*) FROM positions') == 0, '实际录入与策略模拟持仓隔离');

$end = new DateTimeImmutable('2025-10-08');
$dates = [];
for ($date = $end->modify('-245 days'); $date <= $end; $date = $date->modify('+1 day')) {
    if ((int) $date->format('N') <= 5) {
        $dates[] = $date->format('Y-m-d');
    }
}
$other = '601939.SH';
$last = array_key_last($dates);
$weekCloses = [];
foreach ($dates as $i => $day) {
    if ($i < $last - 2) {
        $weekCloses[date('oW', strtotime($day))] = 10 + $i * 0.02;
    }
}
$support = array_sum(array_slice($weekCloses, -20)) / 20;
foreach ([$code, $other] as $symbol) {
    foreach ($dates as $i => $day) {
        $close = 10 + $i * 0.02;
        $volume = 1000;
        if ($symbol === $code && $i >= $last - 2) {
            $close = $support + ($i - $last) * 0.06 + 0.09;
        } elseif ($symbol === $other && $i >= $last - 10) {
            $close = 13.3 + ($i === $last ? 0.24 : 0);
            $volume = $i >= $last - 5 ? 500 : 1000;
        }
        $volume = $i === $last ? 1600 : $volume;
        $db->upsert('daily_quotes', [
            'ts_code' => $symbol, 'trade_date' => $day, 'open' => $close, 'close' => $close,
            'low' => $close - 0.05, 'high' => $close + 0.05, 'volume' => $volume,
        ], ['ts_code', 'trade_date']);
        $db->upsert('daily_execution_quotes', ['ts_code' => $symbol, 'trade_date' => $day, 'open' => $close, 'close' => $close, 'pre_close' => $close], ['ts_code', 'trade_date']);
        $db->upsert('indicators', ['ts_code' => $symbol, 'trade_date' => $day, 'atr20' => 0.2], ['ts_code', 'trade_date']);
    }
}
$day = $end->format('Y-m-d');
$desk = new Desk($db, new Settings($db));
$setups = new Setups($db);
$pullback = array_column($setups->forStock($code, $day), null, 'setup')['pullback'];
$breakout = array_column($setups->forStock($other, $day), null, 'setup')['breakout'];
check($pullback['state'] === 'confirmed' && $breakout['state'] === 'confirmed', '用收盘快照确认趋势回踩和缩量突破');

$data = ['snapshot_date' => $day, 'setup' => 'pullback', 'equity' => 100000, 'cash' => 50000, 'risk_budget' => 600,
    'stock_cap' => 10, 'sector_cap' => 30, 'target_first' => 8, 'target_second' => 15];
$desk->savePlan($code, $data);
$plan = $db->one('SELECT * FROM trade_plans');
check((int) $plan['max_shares'] >= (int) $plan['trial_shares'] && (int) $plan['max_shares'] % 100 === 0
    && (int) $plan['max_shares'] * (float) $plan['entry_high'] + 200 * $pullback['close'] <= 10000
    && (float) $plan['risk_budget'] <= 600, '计划计算同时扣除在手仓位、控制亏损预算并按手数取整');
check(reject(static fn () => $desk->savePlan($code, $data), '已有跟踪'), '重复建立同一股票计划会提示');
$db->exec('UPDATE trade_plans SET created_at = ?', [$day . ' 10:00:00']);
$desk->saveReport($code, ['event_date' => '2025-10-10', 'title' => '三季报', 'source' => '公告', 'confirmed' => 1]);
$desk->recordFill($code, $fill($day, 'buy', 300, 13.0, 3, 7) + ['plan_id' => $plan['id']]);
$snapshot = $desk->snapshot($day, [$code]);
check($snapshot['plans'][0]['decision'] === '事件临近，暂缓开仓或加仓' && $snapshot['positions'][0]['event']['kind'] === 'report', '财报事件关联候选、计划和实际持仓');

$db->exec('UPDATE daily_execution_quotes SET open = 1, close = 1 WHERE ts_code = ? AND trade_date = ?', [$code, $day]);
$snapshot = $desk->snapshot($day, [$code]);
check($snapshot['positions'][0]['stopHit'] && $snapshot['positions'][0]['sellable'] === 200
    && str_contains($snapshot['positions'][0]['action'], '低于保护价'), '事件窗口仍提示开盘越过保护价及可卖股数');
$desk->endPlan((int) $plan['id']);
check($desk->snapshot($day, [$code])['plans'][0]['decision'] === '已取消', '计划可结束，既有成交保留');
