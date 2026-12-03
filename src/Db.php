<?php
declare(strict_types=1);

namespace Bank;

use PDO;
use PDOException;
use RuntimeException;

final class Db
{
    public function __construct(private PDO $pdo, private string $driver)
    {
    }

    public static function connect(array $config): self
    {
        $db = $config['db'] ?? [];
        $driver = (string) ($db['driver'] ?? 'sqlite');
        if ($driver === 'mysql') {
            try {
                return self::connectMysql($db['mysql'] ?? []);
            } catch (PDOException $e) {
                $sqlite = (string) ($db['sqlite_path'] ?? '');
                if ($sqlite === '') {
                    throw new RuntimeException('MySQL 连接失败：' . $e->getMessage(), 0, $e);
                }
                $fallback = self::connectSqlite($sqlite);
                $fallback->mysqlError = $e->getMessage();
                return $fallback;
            }
        }
        $path = (string) ($db['sqlite_path'] ?? (dirname(__DIR__) . '/storage/bank.sqlite'));
        return self::connectSqlite($path);
    }

    public ?string $mysqlError = null;

    private static function connectSqlite(string $path): self
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA synchronous=NORMAL');
        $pdo->exec('PRAGMA foreign_keys=ON');
        return new self($pdo, 'sqlite');
    }

    private static function connectMysql(array $mysql): self
    {
        $host = $mysql['host'] ?? '127.0.0.1';
        $port = (int) ($mysql['port'] ?? 3306);
        $name = $mysql['database'] ?? 'bank_swing';
        $charset = $mysql['charset'] ?? 'utf8mb4';
        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";
        $pdo = new PDO($dsn, (string) ($mysql['username'] ?? 'root'), (string) ($mysql['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        return new self($pdo, 'mysql');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** @return \Generator<array<string,mixed>> */
    public function rows(string $sql, array $params = []): \Generator
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch()) {
            yield $row;
        }
    }

    public function one(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    public function exec(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function execute(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function insertIgnore(string $table, array $row): void
    {
        $cols = array_keys($row);
        $ph = array_map(static fn (string $c): string => ':' . $c, $cols);
        $verb = $this->driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $sql = $verb . ' INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';
        $this->exec($sql, $row);
    }

    public function upsert(string $table, array $row, array $keys): void
    {
        $cols = array_keys($row);
        $ph = array_map(static fn (string $c): string => ':' . $c, $cols);
        $updateCols = array_values(array_filter($cols, static fn (string $c): bool => !in_array($c, $keys, true)));
        if ($this->driver === 'sqlite') {
            $set = implode(',', array_map(static fn (string $c): string => $c . '=excluded.' . $c, $updateCols));
            $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')'
                . ' ON CONFLICT(' . implode(',', $keys) . ') DO UPDATE SET ' . $set;
        } else {
            $set = implode(',', array_map(static fn (string $c): string => $c . '=VALUES(' . $c . ')', $updateCols));
            $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')'
                . ' ON DUPLICATE KEY UPDATE ' . $set;
        }
        $this->exec($sql, $row);
    }
}
