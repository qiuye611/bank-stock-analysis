<?php
declare(strict_types=1);

/**
 * 默认使用 SQLite，便于在未安装 MySQL 的环境直接运行。
 * MySQL 配置可从服务器上的 config.local.php 覆盖。
 */
$config = [
    'db' => [
        'driver' => 'sqlite',
        'sqlite_path' => dirname(__DIR__) . '/storage/bank.sqlite',
        'mysql' => [
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'bank_swing',
            'username' => 'root',
            'password' => '',
            'charset' => 'utf8mb4',
        ],
    ],
    'app' => [
        'timezone' => 'Asia/Shanghai',
        'name' => '银行股波段研究',
    ],
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $config = array_replace_recursive($config, require $local);
}

return $config;
