<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/**
 * The few database calls the engine needs, so it can run on PDO, WordPress or
 * Joomla. SQL uses ? for values and never contains a literal question mark or
 * percent sign.
 */
interface Database
{
    /** Table name prefix, such as "wp_". */
    public function prefix(): string;

    public function isSqlite(): bool;

    /**
     * @param list<int|string|null> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array;

    /**
     * Run a statement and return the number of rows it changed.
     *
     * @param list<int|string|null> $params
     */
    public function execute(string $sql, array $params = []): int;

    public function lastInsertId(): int;

    /** Run $work so that either all of its changes are kept or, if it throws, none of them. */
    public function transaction(callable $work): void;
}
