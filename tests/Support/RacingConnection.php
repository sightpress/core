<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * A connection where another server seems to act between two statements: once `$race` is set, the first `UPDATE` that
 * changes no row is followed, right away and outside any transaction, by the given row being inserted, as if another
 * server had made it at that moment. For testing races on a first row (rate limit windows).
 */
final class RacingConnection extends Connection
{
    /** @var array{table: string, row: array<string, mixed>}|null */
    public ?array $race = null;

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $changed = parent::executeStatement($sql, $params, $types);
        $race = $this->race;
        if ($race !== null && $changed === 0 && str_starts_with(ltrim($sql), 'UPDATE')) {
            $this->race = null;
            parent::insert($race['table'], $race['row']);
        }

        return $changed;
    }
}
