<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\Database;

final class WpdbDatabase implements Database
{
    public function __construct(private readonly \wpdb $wpdb)
    {
    }

    public function prefix(): string
    {
        return $this->wpdb->prefix;
    }

    public function isSqlite(): bool
    {
        return false;
    }

    public function select(string $sql, array $params = []): array
    {
        $rows = $this->wpdb->get_results($this->prepare($sql, $params), ARRAY_A);
        $this->assertOk();

        return $rows ?? [];
    }

    public function execute(string $sql, array $params = []): int
    {
        $rows = $this->wpdb->query($this->prepare($sql, $params));
        $this->assertOk();

        return (int) $rows;
    }

    public function lastInsertId(): int
    {
        return (int) $this->wpdb->insert_id;
    }

    public function transaction(callable $work): void
    {
        $this->execute('START TRANSACTION');
        try {
            $work();
            $this->execute('COMMIT');
        } catch (\Throwable $e) {
            $this->wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    /** @param list<int|string|null> $params */
    private function prepare(string $sql, array $params): string
    {
        if ($params === []) {
            return $sql;
        }
        // wpdb::prepare() has no placeholder for NULL, so write it in directly.
        $i = 0;
        $sql = preg_replace_callback('/\?/', static function () use ($params, &$i): string {
            $value = $params[$i++];

            return $value === null ? 'NULL' : (is_int($value) ? '%d' : '%s');
        }, $sql);
        $values = array_values(array_filter($params, static fn (mixed $value): bool => $value !== null));

        return $values === [] ? $sql : $this->wpdb->prepare($sql, $values);
    }

    private function assertOk(): void
    {
        if ($this->wpdb->last_error !== '') {
            throw new \RuntimeException('Database error: ' . $this->wpdb->last_error);
        }
    }
}
