<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Bank\Db;
use Bank\Indicators\Ta;
use Bank\Price\Levels;
use Bank\Risk\Sizer;
use Bank\Risk\Tax;
use Bank\Schema;
use Bank\Settings;
use Bank\Signal\Engine;
use Bank\Signal\Gates;

$failed = 0;
function check(bool $cond, string $name): void
{
    global $failed;
    if ($cond) {
        echo "PASS {$name}\n";
        return;
    }
    $failed++;
    echo "FAIL {$name}\n";
}

$sma = Ta::sma([1, 2, 3, 4, 5], 3);
check($sma[2] === 2.0 && $sma[3] === 3.0 && $sma[4] === 4.0 && $sma[0] === null, 'SMA');

$levels = Levels::compute(10, 8, 9, 1, [], [], 9, 3, 2, 0.3, 0.5);
check(abs($levels['pivot'] - 9) < 1e-9, '枢轴PP');
check(abs($levels['weak_resistance'] - 10) < 1e-9 && abs($levels['weak_support'] - 8) < 1e-9, '枢轴R1S1');
check(abs($levels['strong_resistance'] - 11) < 1e-9 && abs($levels['strong_support'] - 7) < 1e-9, '枢轴R2S2');
check(abs($levels['take_profit'] - 12) < 1e-9, '止盈取较近');
check(abs($levels['stop_loss'] - 6.5) < 1e-9, '止损取更低');
$replaced = Levels::compute(10, 8, 9, 1, [11.2], [6.8], 9, 3, 2);
check(abs($replaced['strong_resistance'] - 11.2) < 1e-9 && abs($replaced['strong_support'] - 6.8) < 1e-9, '摆动点替换');
check($replaced['pivot_method'] === 'pivot+atr+swing', '融合方法标记');

$sized = Sizer::compute(0.35, 3.0, 0.2, 0.2, 22);
check(abs($sized['fraction'] - 0.08) < 1e-9, '半凯利估值加成');
check(Tax::rate(25) === 0.20 && Tax::rate(40) === 0.10 && Tax::rate(400) === 0.0, '红利税分档');
$tax = Tax::assess(10, 0.3, 40, 10000, ['commission' => 0.00025, 'stamp' => 0.0005, 'slippage' => 0.001, 'impact' => 0.0005]);
check(abs($tax['gross'] - 3000) < 1e-6 && abs($tax['net'] - 2700) < 1e-6, '税后股息');
check(Gates::breakoutHolds([10, 10.2, 10.4], 10, 0.03) && !Gates::breakoutHolds([9.8, 10.1, 9.9], 10, 0.03), '突破确认');

$params = [
    'ma_trend' => 120, 'ma_mid' => 60, 'ma_pullback' => 30, 'ma_short' => 20,
    'rsi_low' => 30, 'rsi_high' => 70, 'atr_stop' => 2, 'trail_dd' => 0.08,
    'pullback_band' => 0.01, 'volume_boost' => 1.2, 'vol_low' => 30, 'vol_high' => 90,
    'pb_block' => 70, 'pb_bonus' => 30, 'quality_min' => 2, 'k_weak' => 0.3, 'k_strong' => 0.5,
    'cooldown' => 5, 'position_cap' => 0.25, 'position_floor' => 0.02, 'kelly_p' => 0.35, 'kelly_b' => 3,
];
$window = [];
for ($i = 0; $i < 8; $i++) {
    $window[] = [
        'trade_date' => sprintf('2026-01-%02d', $i + 1),
        'open' => 9.9, 'high' => $i === 0 ? 12 : 10.05, 'low' => 9.8, 'close' => 10,
        'volume' => 1000, 'ma20' => 10, 'ma30' => 10.05, 'ma60' => 8, 'ma120' => 9,
        'rsi14' => 40, 'macd_dif' => 0.01, 'macd_dea' => 0.02, 'macd_hist' => -0.01,
        'boll_mid' => 10, 'boll_upper' => 11, 'boll_lower' => 9.2, 'atr20' => 0.2,
        'volume_ratio' => 1.0, 'vol_pct_20d' => 50, 'weekly_trend' => 'up',
    ];
}
$window[5]['rsi14'] = 28;
$window[6]['rsi14'] = 32;
$window[6]['macd_dif'] = 0.01;
$window[6]['macd_dea'] = 0.02;
$window[7]['rsi14'] = 36;
$window[7]['macd_dif'] = 0.05;
$window[7]['macd_dea'] = 0.03;
$window[7]['macd_hist'] = 0.02;
$window[7]['volume_ratio'] = 1.4;
$decision = Gates::evaluate($window, [
    'sector_regime' => 'tailwind',
    'weekly_trend' => 'up',
    'pb_pct' => 22,
    'north_5d' => 1,
    'etf_5d' => 1,
    'macro_window' => false,
    'exdiv_window' => false,
    'in_position' => false,
    'below_strong_support' => false,
    'above_strong_resistance' => false,
], $params);
check($decision['direction'] === 'buy' && $decision['grade'] === 'strong' && $decision['score'] >= 3, '买入门控强信号');

$blocked = Gates::evaluate($window, [
    'sector_regime' => 'tailwind', 'weekly_trend' => 'up', 'pb_pct' => 85,
    'north_5d' => 1, 'etf_5d' => 1, 'macro_window' => false, 'exdiv_window' => false,
    'in_position' => false, 'below_strong_support' => false, 'above_strong_resistance' => false,
], $params);
check($blocked['direction'] === null, '高估值禁止买入');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db = new Db($pdo, 'sqlite');
(new Schema($db))->migrate();
$settings = new Settings($db);
$date = '2026-01-08';
foreach ($window as $bar) {
    $db->upsert('daily_quotes', [
        'trade_date' => $bar['trade_date'], 'ts_code' => '601398.SH',
        'open' => $bar['open'], 'high' => $bar['high'], 'low' => $bar['low'], 'close' => $bar['close'],
        'volume' => 1000, 'amount' => 10000, 'pct_chg' => 0, 'pre_close' => 10,
    ], ['trade_date', 'ts_code']);
    $db->upsert('indicators', [
        'trade_date' => $bar['trade_date'], 'ts_code' => '601398.SH',
        'ma20' => $bar['ma20'], 'ma30' => $bar['ma30'], 'ma60' => $bar['ma60'], 'ma120' => $bar['ma120'],
        'ema12' => 10, 'ema30' => 9, 'rsi14' => $bar['rsi14'],
        'macd_dif' => $bar['macd_dif'], 'macd_dea' => $bar['macd_dea'], 'macd_hist' => $bar['macd_hist'],
        'boll_mid' => $bar['boll_mid'], 'boll_upper' => $bar['boll_upper'], 'boll_lower' => $bar['boll_lower'],
        'atr20' => $bar['atr20'], 'vol_ma5' => 800, 'volume_ratio' => $bar['volume_ratio'],
        'vol_pct_20d' => 50, 'weekly_trend' => 'up', 'rs_slope_20d' => 0.01,
    ], ['trade_date', 'ts_code']);
}
$db->upsert('sector_status', [
    'trade_date' => $date, 'index_code' => 'BK0475', 'close' => 1000, 'ma60' => 900, 'ma120' => 800,
    'ma60_slope' => 0.01, 'regime' => 'tailwind', 'vol_pct_20d' => 40, 'ret_60d' => 0.05,
], ['trade_date']);
$db->upsert('capital_flow', [
    'trade_date' => $date, 'north_net' => 1, 'north_sum_5d' => 1, 'north_sum_20d' => 1,
    'broad_etf_net' => 1, 'broad_etf_sum_5d' => 1, 'bank_etf_net' => 1, 'bank_etf_sum_5d' => 1, 'margin_bal' => null,
], ['trade_date']);
$db->upsert('valuation', [
    'trade_date' => $date, 'ts_code' => '601398.SH', 'pb' => 0.5, 'pe_ttm' => 5, 'div_yield' => 5,
    'pb_pct_5y' => 22, 'pe_pct_5y' => 20, 'div_pct_5y' => 60,
], ['trade_date', 'ts_code']);
$levelRow = $levels;
$levelRow['trade_date'] = $date;
$levelRow['ts_code'] = '601398.SH';
$levelRow['location_tag'] = '弱支撑与分水岭之间';
$levelRow['caution'] = null;
foreach ($levelRow as $k => $v) {
    if (is_float($v)) {
        $levelRow[$k] = round($v, 4);
    }
}
$db->upsert('price_levels', $levelRow, ['trade_date', 'ts_code']);
$made = (new Engine($db, $settings))->runDate($date);
$signal = $db->one("SELECT * FROM signals WHERE ts_code = '601398.SH' AND trade_date = :d", ['d' => $date]);
$position = $db->one("SELECT * FROM positions WHERE ts_code = '601398.SH' AND status = 'open'");
check($made === 1 && $signal && $signal['direction'] === 'buy' && $signal['grade'] === 'strong', '引擎写入买入信号');
check($position !== null && abs((float) $position['entry_price'] - 10) < 1e-6, '状态机开仓');
$sign = Bank\Push\Feishu::sign('secret', 1600000000);
check(strlen($sign) > 10, '飞书签名可生成');

echo $failed === 0 ? "ALL PASSED\n" : "FAILED {$failed}\n";
exit($failed === 0 ? 0 : 1);
