<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Bank\Data\EastMoney;
use Bank\Data\Pipeline;
use Bank\Db;
use Bank\Logger;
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
    if ($check) {
        $print([
            'driver' => $db->driver(),
            'market_closed' => $closed,
            'last_success' => $lastSuccess,
            'coverage' => (new EastMoney($db))->closeCoverage($date, $suspended),
        ]);
        exit(0);
    }
    if ($lastSuccess === $date && (new EastMoney($db))->closeCoverage($date, $suspended)['ready']) {
        exit(0);
    }

    $pipeline = new Pipeline($db, $settings, new Logger($db));
    $report = $pipeline->run(['quotes', 'factors', 'signals', 'narrative', 'health'], $say, $date, $suspended);
    if ($report['coverage']['ready']) {
        $settings->set('data.close_last_success', $date);
    }
    $print($report);
    exit($report['coverage']['ready'] ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
