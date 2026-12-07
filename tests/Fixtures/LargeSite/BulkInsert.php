<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Fixtures\LargeSite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Writes many rows into one table with multi-row `INSERT`s, which every engine of the DB matrix runs (H-2.0): the
 * large site fixture would take minutes with one statement per row on a server database.
 */
final class BulkInsert
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    private int $written = 0;

    /**
     * @param list<string>                $columns
     * @param array<string, ParameterType> $types columns that aren't strings or integers (booleans on PostgreSQL)
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
        private readonly array $columns,
        private readonly array $types = [],
        private readonly int $chunk = 200,
    ) {
    }

    /**
     * @param array<string, mixed> $row one value for each column
     */
    public function add(array $row): void
    {
        $this->rows[] = $row;
        if (count($this->rows) >= $this->chunk) {
            $this->flush();
        }
    }

    /**
     * Writes what is left; returns how many rows were written in all.
     */
    public function flush(): int
    {
        if ($this->rows === []) {
            return $this->written;
        }
        $values = [];
        $types = [];
        $placeholders = '(' . implode(', ', array_fill(0, count($this->columns), '?')) . ')';
        foreach ($this->rows as $row) {
            foreach ($this->columns as $column) {
                $values[] = $row[$column] ?? null;
                $types[] = $this->types[$column] ?? (is_int($row[$column] ?? null) ? ParameterType::INTEGER : ParameterType::STRING);
            }
        }
        $this->connection->executeStatement(
            sprintf('INSERT INTO %s (%s) VALUES %s', $this->table, implode(', ', $this->columns), implode(', ', array_fill(0, count($this->rows), $placeholders))),
            $values,
            $types,
        );
        $this->written += count($this->rows);
        $this->rows = [];

        return $this->written;
    }
}
