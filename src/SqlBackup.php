<?php
declare(strict_types=1);

namespace Bank;

use PDO;
use RuntimeException;

final class SqlBackup
{
    public function __construct(private Db $db)
    {
    }

    public function export(string $directory): string
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建备份目录');
        }
        $file = $directory . '/bank-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sql';
        $temporary = $file . '.part';
        $mysql = $this->db->driver() === 'mysql';
        $pdo = $this->db->pdo();
        $buffered = $mysql ? $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) : null;
        $stream = fopen($temporary, 'xb');
        if ($stream === false) {
            throw new RuntimeException('无法创建备份文件');
        }
        try {
            if (PHP_OS_FAMILY !== 'Windows' && !chmod($temporary, 0600)) {
                throw new RuntimeException('无法设置备份文件权限');
            }
            if ($mysql) {
                $this->db->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }
            $this->db->transaction(fn () => $this->dump($stream, $mysql));
            $flushed = fflush($stream);
            fclose($stream);
            if (!$flushed || !rename($temporary, $file)) {
                throw new RuntimeException('无法完成备份文件');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
            if ($mysql) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            }
        }
        $files = glob($directory . '/bank-*.sql') ?: [];
        rsort($files);
        foreach (array_slice($files, 7) as $old) {
            unlink($old);
        }
        return $file;
    }

    private function dump(mixed $stream, bool $mysql): void
    {
        $tables = (new Schema($this->db))->tableNames();
        $this->write($stream, '-- Bank swing backup ' . date('c') . ' (' . $this->db->driver() . ")\n");
        if ($mysql) {
            $this->write($stream, "SET NAMES utf8mb4;\n");
        }
        foreach ($tables as $table) {
            $schema = $mysql
                ? ($this->db->one('SHOW CREATE TABLE `' . $table . '`')['Create Table'] ?? null)
                : $this->db->value("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
            if (!is_string($schema) || $schema === '') {
                throw new RuntimeException('无法读取备份表结构：' . $table);
            }
            $this->write($stream, $schema . ";\n");
        }
        $this->write($stream, $mysql ? "START TRANSACTION;\n" : "BEGIN TRANSACTION;\n");
        foreach ($tables as $table) {
            $prefix = null;
            foreach ($this->db->rows('SELECT * FROM `' . $table . '`') as $row) {
                $prefix ??= 'INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES (';
                $values = array_map(fn (mixed $value): string => $this->literal($value, $mysql), $row);
                $this->write($stream, $prefix . implode(',', $values) . ");\n");
            }
            if (!$mysql) {
                foreach ($this->db->rows("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$table]) as $index) {
                    $this->write($stream, $index['sql'] . ";\n");
                }
            }
        }
        $this->write($stream, "COMMIT;\n");
    }

    private function write(mixed $stream, string $sql): void
    {
        if (fwrite($stream, $sql) !== strlen($sql)) {
            throw new RuntimeException('写入备份失败，请检查剩余磁盘空间');
        }
    }

    private function literal(mixed $value, bool $mysql): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value) => (string) $value,
            is_float($value) => json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            $mysql => "CONVERT(X'" . bin2hex((string) $value) . "' USING utf8mb4)",
            str_contains((string) $value, "\0") => "CAST(X'" . bin2hex((string) $value) . "' AS TEXT)",
            default => $this->db->pdo()->quote((string) $value) ?: throw new RuntimeException('无法转义备份数据'),
        };
    }
}
