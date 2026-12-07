<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Queries;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/**
 * The driver side of {@see QueryCounter}: every connection it opens counts.
 */
final class CountingDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly QueryCounter $counter)
    {
        parent::__construct($driver);
    }

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        return new CountingConnection(parent::connect($params), $this->counter);
    }
}
