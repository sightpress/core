<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use SightPress\Module\Migration\MigrationProvider;

/**
 * The cache module's table: tag versions for the `database` store (ADR-0096).
 */
final readonly class CacheMigrations implements MigrationProvider
{
    public function namespace(): string
    {
        return __NAMESPACE__ . '\Migrations';
    }

    public function directory(): string
    {
        return __DIR__ . '/Migrations';
    }
}
