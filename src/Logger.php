<?php
declare(strict_types=1);

namespace Bank;

final class Logger
{
    public function __construct(private ?Db $db = null)
    {
    }

    public function info(string $category, string $action, string $detail = ''): void
    {
        $this->write($category, $action, 'ok', $detail);
    }

    public function error(string $category, string $action, string $detail = ''): void
    {
        $this->write($category, $action, 'error', $detail);
    }

    public function write(string $category, string $action, string $result, string $detail = ''): void
    {
        $line = date('Y-m-d H:i:s') . " [$result] $category/$action $detail\n";
        $dir = root_path() . '/storage/logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/app.log', $line, FILE_APPEND);
        if ($this->db) {
            try {
                $this->db->exec(
                    'INSERT INTO operation_logs (created_at, category, action, result, detail) VALUES (:created_at, :category, :action, :result, :detail)',
                    [
                        'created_at' => date('Y-m-d H:i:s'),
                        'category' => $category,
                        'action' => $action,
                        'result' => $result,
                        'detail' => mb_substr($detail, 0, 4000),
                    ]
                );
            } catch (\Throwable) {
            }
        }
    }
}
