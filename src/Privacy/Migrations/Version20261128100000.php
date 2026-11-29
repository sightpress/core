<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Migrations;

use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * Requests for a person's data and for erasing it (GD-3, GD-4, stage-5 gap 5): claimed by `schedule:run`, like the
 * SMS outbox.
 */
final class Version20261128100000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Create the privacy_request table.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('privacy_request');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('kind', Types::STRING, ['length' => 20]);
        $table->addColumn('user_id', Types::INTEGER);
        $table->addColumn('requested_by', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('status', Types::STRING, ['length' => 20]);
        $table->addColumn('requested_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('due_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('started_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('finished_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('file_path', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('expires_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $table->addIndex(['status', 'due_at'], 'privacy_request_due');
        $table->addIndex(['user_id'], 'privacy_request_user');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('privacy_request');
    }
}
