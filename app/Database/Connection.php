<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Config;
use PDO;
use PDOException;
use RuntimeException;

/**
 * PDO MySQL/MariaDB connection manager with prepared statements and transaction support.
 */
final class Connection
{
    private ?PDO $pdo = null;

    /** @var array<string, mixed> */
    private array $dbConfig;

    /**
     * @param array<string, mixed> $dbConfig
     */
    public function __construct(array $dbConfig)
    {
        $this->dbConfig = $dbConfig;
    }

    public static function fromConfig(Config $config): self
    {
        $db = $config->get('db', []);
        return new self(is_array($db) ? $db : []);
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $host = (string) ($this->dbConfig['host'] ?? 'localhost');
        $port = (int) ($this->dbConfig['port'] ?? 3306);
        $database = (string) ($this->dbConfig['database'] ?? '');
        $username = (string) ($this->dbConfig['username'] ?? '');
        $password = (string) ($this->dbConfig['password'] ?? '');
        $charset = (string) ($this->dbConfig['charset'] ?? 'utf8mb4');

        if ($database === '' || $username === '') {
            throw new RuntimeException('Database configuration is incomplete. Check DB_DATABASE and DB_USERNAME in .env.');
        }

        // Validate charset strictly to prevent DSN injection
        if (!in_array($charset, ['utf8mb4', 'utf8'], true)) {
            $charset = 'utf8mb4';
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE {$charset}_unicode_ci",
            PDO::ATTR_TIMEOUT => 5,
        ];

        $attempts = 0;
        $lastException = null;
        while ($attempts < 2) {
            try {
                $this->pdo = new PDO($dsn, $username, $password, $options);
                return $this->pdo;
            } catch (PDOException $e) {
                $lastException = $e;
                $attempts++;
                usleep(150000);
            }
        }

        throw new RuntimeException('Failed to connect to MySQL/MariaDB database: ' . ($lastException?->getMessage() ?? 'unknown error'));
    }

    /**
     * Execute a callback within a database transaction.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }

        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $rows = $this->query($sql, $params)->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function fetchColumn(string $sql, array $params = []): mixed
    {
        return $this->query($sql, $params)->fetchColumn();
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo()->lastInsertId();
    }
}
