<?php

declare(strict_types=1);

namespace SightPress\Core\Cache\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * The page cache's tag versions for the `database` store (H-2.1, ADR-0096): `cache_tags`, in the shape Symfony
 * Cache's DBAL adapter reads (its id is binary on MySQL and MariaDB, so ids that differ only in case stay apart), so
 * a purge on one app server reaches every other one. Made here rather than by the adapter on first use, so every
 * engine of the DB matrix gets it from the migrations like any other table. The adapter makes the same table by itself
 * when a site is visited after an update and before `site:migrate`; then there is nothing left to do.
 */
final class Version20261207100000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Create the cache_tags table.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable(CachePools::TAGS_TABLE)) {
            return;
        }
        $table = $schema->createTable(CachePools::TAGS_TABLE);
        $table->addColumn('item_id', match (true) {
            $this->platform instanceof AbstractMySQLPlatform => Types::BINARY,
            $this->platform instanceof SQLitePlatform => Types::TEXT,
            default => Types::STRING,
        }, ['length' => 255]);
        $table->addColumn('item_data', Types::BLOB, ['length' => 16_777_215]);
        $table->addColumn('item_lifetime', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
        $table->addColumn('item_time', Types::INTEGER, ['unsigned' => true]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('item_id')->create());
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable(CachePools::TAGS_TABLE);
    }
}
