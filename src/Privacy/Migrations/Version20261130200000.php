<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Migrations;

use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * Deleting accounts (GD-4, ADR-0084): which accounts were erased, with a keyed hash of the address and never the
 * address, and whether an account waiting to be erased could sign in before (so that signing in cancels it).
 */
final class Version20261130200000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Create the erasure_log table and add was_active to privacy_request.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('erasure_log');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('user_id', Types::INTEGER);
        $table->addColumn('email_hash', Types::STRING, ['length' => 64]);
        $table->addColumn('key_id', Types::STRING, ['length' => 16]);
        $table->addColumn('erased_at', Types::DATETIME_IMMUTABLE);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $table->addIndex(['user_id'], 'erasure_log_user');
        $schema->getTable('privacy_request')->addColumn('was_active', Types::BOOLEAN, ['default' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('privacy_request')->dropColumn('was_active');
        $schema->dropTable('erasure_log');
    }
}
