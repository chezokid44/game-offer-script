<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use PDO;

final class PdoDatabase implements Database
{
    private readonly PDO $pdo;

    public function __construct(string $dsn, ?string $user = null, ?string $password = null, private readonly string $prefix = '')
    {
        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($this->isSqlite()) {
            // Wait for a running price check instead of failing with "database is locked".
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        }
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function isSqlite(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public function select(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $this->run($statement, $params);

        return $statement->fetchAll();
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $this->run($statement, $params);

        return $statement->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function transaction(callable $work): void
    {
        $this->pdo->beginTransaction();
        try {
            $work();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @param list<int|string|null> $params */
    private function run(\PDOStatement $statement, array $params): void
    {
        foreach ($params as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $statement->execute();
    }
}
