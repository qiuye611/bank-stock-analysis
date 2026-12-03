<?php
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Bank\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__ . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set(app_config()['app']['timezone'] ?? 'Asia/Shanghai');

function app_db(): Bank\Db
{
    static $db;
    if ($db === null) {
        $db = Bank\Db::connect(app_config());
        (new Bank\Schema($db))->migrate();
    }
    return $db;
}

function app_settings(): Bank\Settings
{
    static $settings;
    if ($settings === null) {
        $settings = new Bank\Settings(app_db());
    }
    return $settings;
}

function app_logger(): Bank\Logger
{
    static $logger;
    if ($logger === null) {
        $logger = new Bank\Logger(app_db());
    }
    return $logger;
}
