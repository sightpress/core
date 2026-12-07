<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Queries;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * A prepared statement of {@see QueryCounter}: each execution counts.
 */
final class CountingStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly string $sql, private readonly QueryCounter $counter)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        $this->counter->record($this->sql);

        return parent::execute();
    }
}
