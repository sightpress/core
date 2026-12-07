<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Queries;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * A prepared statement of {@see QueryCounter}: each execution counts, with the values bound to it (so a test can ask
 * the database how it runs the statement, H-2.5).
 */
final class CountingStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly string $sql, private readonly QueryCounter $counter)
    {
        parent::__construct($statement);
    }

    /** @var array<int|string, array{mixed, ParameterType}> */
    private array $values = [];

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->values[$param] = [$value, $type];
        parent::bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $this->counter->record($this->sql, $this->values);

        return parent::execute();
    }
}
