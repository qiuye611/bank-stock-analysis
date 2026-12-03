<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Bank\Data\EastMoney;
use Bank\Data\Pipeline;
use Bank\Db;
use Bank\Logger;
use Bank\Push\DingTalk;
use Bank\Settings;

$options = array_slice($argv, 1);
if (array_diff($options, ['--check', '--require-mysql'])) {
    fwrite(STDERR, "用法：php cli/daily_close.php [--check] [--require-mysql]\n");
    exit(1);
}

$check = in_array('--check', $options, true);
date_default_timezone_set('Asia/Shanghai');
$now = new DateTimeImmutable();
$date = $now->format('Y-m-d');
$closed = (int) $now->format('N') >= 6;
foreach (require root_path() . '/config/market-closures.php' as [$from, $to]) {
    $closed = $closed || ($date >= $from && $date <= $to);
}
if (!$check && ($closed || $now->format('H:i') < '15:05')) {
    exit(0);
}

$say = static function (string $message): void {
    echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
};
$print = static function (array $report): void {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
};

try {
    if (!$check) {
        $lock = fopen(root_path() . '/storage/daily-close.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('无法打开更新任务锁');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            if (!$wouldBlock) {
                throw new RuntimeException('无法锁定更新任务');
            }
            exit(0);
        }
    }

    $config = app_config();
    if (in_array('--require-mysql', $options, true)) {
        if (($config['db']['driver'] ?? '') !== 'mysql') {
            throw new RuntimeException('线上更新任务要求 MySQL 配置');
        }
        $config['db']['sqlite_path'] = '';
    }
    $db = Db::connect($config);
    if ($db->mysqlError !== null) {
        throw new RuntimeException('MySQL 连接失败，更新已停止');
    }
    $settings = new Settings($db);
    $suspended = $config['app']['close_suspensions'][$date] ?? [];
    $lastSuccess = $settings->get('data.close_last_success');
    $coverage = (new EastMoney($db))->closeCoverage($date, $suspended, $settings->quoteAdjustment());
    if ($check) {
        $print([
            'driver' => $db->driver(),
            'market_closed' => $closed,
            'last_success' => $lastSuccess,
            'coverage' => $coverage,
            'reference_sync_date' => $settings->get('data.close_reference_date'),
        ]);
        exit(0);
    }
    $logger = new Logger($db);
    $report = [];
    $refreshQuotes = $lastSuccess !== $date || !$coverage['ready'];
    $refreshReference = $settings->get('data.close_reference_date') !== $date;
    if ($refreshQuotes || $refreshReference) {
        $steps = $refreshQuotes ? ['quotes'] : [];
        if ($refreshReference) {
            array_push($steps, 'valuation', 'dividend', 'macro', 'flow');
        }
        array_push($steps, 'factors', 'signals', 'narrative', 'health');
        $pipeline = new Pipeline($db, $settings, $logger);
        $report = $pipeline->run($steps, $say, $date, $suspended);
        $report['coverage'] ??= $coverage;
        if ($refreshReference) {
            $settings->set('data.close_reference_date', $date);
        }
        if (!$report['coverage']['ready']) {
            $print($report);
            exit(2);
        }
        $settings->set('data.close_last_success', $date);
    }
    if ($settings->enabled('dingtalk.enabled')) {
        $delivery = (new DingTalk($db, $settings))->publish($date);
        if ($delivery['sent'] || $delivery['failed']) {
            $report['dingtalk'] = $delivery;
            $logger->write('push', 'dingtalk', $delivery['failed'] ? 'error' : 'ok', json_encode($delivery, JSON_UNESCAPED_UNICODE));
        }
    }
    if ($report) {
        $print($report);
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
