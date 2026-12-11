<?php

declare(strict_types=1);

namespace SightPress\Core\Cache\Migrations;

use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Http\RateLimit\DatabaseRateLimitStore;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * Rate limits for the `database` store (H-1.4, ADR-0102): `rate_limit`, one row per key and time window, so every app
 * server counts the same hits. The key is a policy name and a keyed hash, never an address.
 */
final class Version20261208100000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Create the rate_limit table.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable(DatabaseRateLimitStore::TABLE);
        $table->addColumn('limit_key', Types::STRING, ['length' => 100]);
        $table->addColumn('window_start', Types::BIGINT);
        $table->addColumn('hits', Types::INTEGER);
        $table->addColumn('expires_at', Types::BIGINT);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('limit_key', 'window_start')->create());
        $table->addIndex(['expires_at'], 'rate_limit_expires_idx');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable(DatabaseRateLimitStore::TABLE);
    }
}
