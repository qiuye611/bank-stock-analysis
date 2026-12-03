<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Bank\Backtest\Runner;
use Bank\Db;
use Bank\Indicators\Ta;
use Bank\Risk\Tax;
use Bank\Schema;
use Bank\Settings;

const CODE = '601398.SH';
const DATES = ['2026-01-05', '2026-01-06', '2026-01-07', '2026-01-08', '2026-01-09',
    '2026-01-12', '2026-01-13', '2026-01-14', '2026-01-15', '2026-01-16'];

function check(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }
    echo "PASS {$name}\n";
}

function fixture(string $case): Db
{
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db = new Db($pdo, 'sqlite');
    (new Schema($db))->migrate();
    foreach (DATES as $i => $date) {
        $db->upsert('daily_quotes', ['trade_date' => $date, 'ts_code' => '600036.SH', 'close' => 10, 'volume' => 1000], ['trade_date', 'ts_code']);
        if ($case === 'suspended' && $i === 8) {
            continue;
        }
        $close = $i === 7 ? 10.06 : ($i < 5 ? 9.9 : 10);
        $db->upsert('daily_quotes', [
            'trade_date' => $date, 'ts_code' => CODE, 'open' => 10, 'high' => 10.1, 'low' => 9.85,
            'close' => $close, 'volume' => 1000,
        ], ['trade_date', 'ts_code']);
        $db->upsert('indicators', [
            'trade_date' => $date, 'ts_code' => CODE, 'ma20' => 10, 'ma30' => 10, 'ma60' => 8, 'ma120' => 9,
            'rsi14' => match ($i) {4 => 28, 5 => 36, 7 => 75, default => 40},
            'macd_dif' => $i < 5 ? 0.01 : 0.05, 'macd_dea' => 0.02, 'macd_hist' => $i < 5 ? -0.01 : 0.03,
            'boll_lower' => 9, 'boll_upper' => $i === 7 ? 10.06 : 11, 'atr20' => 0.2,
            'volume_ratio' => $i === 5 ? 1.4 : 1, 'vol_pct_20d' => 50,
        ], ['trade_date', 'ts_code']);
        if ($case === 'legacy') {
            continue;
        }
        $open = $i >= 8 ? 10.04 : 10;
        if ($i === 6 && $case === 'limit_up') {
            $open = 11;
        } elseif ($i === 8 && $case === 'limit_down') {
            $open = 9;
        } elseif ($i >= 8 && in_array($case, ['dividend', 'ineligible', 'ex_limit'], true)) {
            $open = $case === 'ex_limit' ? 9.0 : 9.54;
            $close = 9.5;
        }
        $db->upsert('daily_execution_quotes', [
            'ts_code' => CODE, 'trade_date' => $date, 'open' => $open, 'close' => $close, 'pre_close' => 10,
        ], ['ts_code', 'trade_date']);
    }
    if (in_array($case, ['dividend', 'ineligible', 'ex_limit'], true)) {
        $db->upsert('dividend_calendar', [
            'ts_code' => CODE, 'record_date' => $case === 'ineligible' ? DATES[5] : DATES[7],
            'ex_date' => DATES[8], 'pay_date' => DATES[9], 'dps' => 0.5,
        ], ['ts_code', 'ex_date']);
    }
    return $db;
}

function compare(string $case): array
{
    $db = fixture($case);
    return (new Runner($db, new Settings($db)))->compare([CODE], DATES[0], DATES[9]);
}

$weeks = [];
$first = new DateTimeImmutable('2024-01-01');
for ($i = 0; $i < 29; $i++) {
    $weeks[] = ['trade_date' => $first->modify('+' . $i . ' weeks')->format('Y-m-d'), 'close' => 100];
}
$weeks[] = ['trade_date' => '2024-07-22', 'close' => 110];
$withFriday = [...$weeks, ['trade_date' => '2024-07-26', 'close' => 90]];
check(Ta::weeklyTrend($weeks)['2024-07-22'] === 'up'
    && Ta::weeklyTrend($withFriday)['2024-07-22'] === 'up'
    && Ta::weeklyTrend($withFriday)['2024-07-26'] === 'down', '周线趋势按当日可见数据计算');

$case = compare('cost')['strategies']['basic'];
$shares = 0.1 / 1.00025 / 10.015;
$net = $shares * 10.04 * 0.9985 * 0.99925;
check($case['metrics']['trades'] === 1 && (float) $case['metrics']['win_rate'] === 0.0
    && abs($case['trades'][0]['pnl_pct'] - ($net / 0.1 - 1) * 100) < 1e-10
    && abs($case['metrics']['total_return'] - ($net - 0.1)) < 1e-10, '单笔盈亏、胜率和组合净值使用同一费用口径');

$case = compare('suspended')['strategies']['basic'];
check($case['equity'][7]['equity'] === $case['equity'][8]['equity']
    && $case['trades'][0]['exit_date'] === DATES[9], '停牌持仓按前收估值，卖单复牌后继续尝试');

$case = compare('limit_down')['strategies']['basic'];
check($case['trades'][0]['exit_date'] === DATES[9], '使用未复权参考价识别开盘跌停并顺延卖单');
$case = compare('limit_up')['strategies']['basic'];
check($case['metrics']['exposure'] === 0.0, '使用未复权参考价识别开盘涨停并取消买单');

$eligible = compare('dividend')['strategies']['basic'];
$ineligible = compare('ineligible')['strategies']['basic'];
$netBeforeDividend = $shares * 9.54 * 0.9985 * 0.99925;
$afterTaxDividend = $shares * 0.5 * 0.8;
check($eligible['trades'][0]['exit_date'] === DATES[8]
    && abs($eligible['trades'][0]['pnl_pct'] - (($netBeforeDividend + $afterTaxDividend) / 0.1 - 1) * 100) < 1e-10
    && abs($eligible['metrics']['total_return'] - ($netBeforeDividend + $afterTaxDividend - 0.1)) < 1e-10
    && abs($ineligible['metrics']['total_return'] - ($netBeforeDividend - 0.1)) < 1e-10, '分红按登记日确认，除息日卖出仍享有分红并扣税');
$case = compare('ex_limit')['strategies']['basic'];
check($case['trades'][0]['exit_date'] === DATES[8], '除息日先扣每股现金分红，再计算涨跌停价');
check(Tax::rateForDates('2024-01-31', '2024-02-29') === 0.20
    && Tax::rateForDates('2024-01-31', '2024-03-01') === 0.10
    && Tax::rateForDates('2024-01-31', '2025-02-01') === 0.0, '红利税按实际买卖日及自然月、年边界计算');

$legacy = compare('legacy');
check(count($legacy['warnings']) === 1 && $legacy['strategies']['basic']['metrics']['trades'] === 1, '旧行情可运行并明确提示限制');

$db = fixture('cost');
$runner = new Runner($db, new Settings($db));
check(isset($runner->compare(['600036.SH'], DATES[0], DATES[9])['error'])
    && isset($runner->walkForward('600036.SH', DATES[0], DATES[9])['error']), '缺少所选股票的有效行情和指标时拒绝输出平盘结果');

$db->upsert('price_levels', ['ts_code' => CODE, 'trade_date' => DATES[6], 'stop_loss' => 9.5], ['ts_code', 'trade_date']);
$db->exec('UPDATE daily_quotes SET close = 9.4 WHERE ts_code = ? AND trade_date = ?', [CODE, DATES[7]]);
$db->exec('UPDATE daily_quotes SET close = 9.3 WHERE ts_code = ? AND trade_date = ?', [CODE, DATES[8]]);
$levels = array_column($runner->levelStats([CODE], DATES[0], DATES[9], 1)['summary'], null, 'name');
check($levels['stop_loss']['base'] === 1 && $levels['stop_loss']['touch'] === 1
    && $levels['stop_loss']['hold_rate'] === 1, '用下一根日线检验止损档，后续收盘评价结果');
