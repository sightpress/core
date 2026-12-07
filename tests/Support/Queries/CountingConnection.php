<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Queries;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * The connection side of {@see QueryCounter}: plain queries count when they run, prepared ones when executed.
 */
final class CountingConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly QueryCounter $counter)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new CountingStatement(parent::prepare($sql), $sql, $this->counter);
    }

    public function query(string $sql): Result
    {
        $this->counter->record($sql);

        return parent::query($sql);
    }

    public function exec(string $sql): int|string
    {
        $this->counter->record($sql);

        return parent::exec($sql);
    }
}
