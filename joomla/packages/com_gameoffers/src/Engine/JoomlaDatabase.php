<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Engine;

defined('_JEXEC') or die;

use GameOffers\Engine\Database;
use Joomla\Database\DatabaseInterface;

final class JoomlaDatabase implements Database
{
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    public function prefix(): string
    {
        return $this->db->getPrefix();
    }

    public function isSqlite(): bool
    {
        return false;
    }

    public function select(string $sql, array $params = []): array
    {
        return $this->db->setQuery($this->fill($sql, $params))->loadAssocList();
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->db->setQuery($this->fill($sql, $params))->execute();

        return $this->db->getAffectedRows();
    }

    public function lastInsertId(): int
    {
        return (int) $this->db->insertid();
    }

    public function transaction(callable $work): void
    {
        $this->db->transactionStart();
        try {
            $work();
            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }
    }

    /** @param list<int|string|null> $params */
    private function fill(string $sql, array $params): string
    {
        $i = 0;

        return preg_replace_callback('/\?/', function () use ($params, &$i): string {
            $value = $params[$i++];

            return match (true) {
                $value === null => 'NULL',
                is_int($value) => (string) $value,
                default => $this->db->quote($value),
            };
        }, $sql);
    }
}
