<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$steps = array_slice($argv, 1);
if (!$steps) {
    $steps = ['all'];
}
$pipeline = new Bank\Data\Pipeline(app_db(), app_settings(), app_logger());
if (in_array('demo', $steps, true)) {
    $rows = $pipeline->seedDemo();
    echo "演示行情 {$rows} 行\n";
    $steps = array_values(array_diff($steps, ['demo']));
    if (!$steps) {
        $steps = ['factors', 'signals', 'narrative', 'health'];
    }
}
try {
    $report = $pipeline->run($steps, static function (string $message): void {
        echo date('H:i:s') . ' ' . $message . PHP_EOL;
    });
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
