<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Migrations;

use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * What people agreed to, the version of the text, when, and when they withdrew it (GD-7, ADR-0083). The user module's
 * migration of the same day copies the consents to text messages given before.
 */
final class Version20261130100000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Create the consent_record table.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('consent_record');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('user_id', Types::INTEGER);
        $table->addColumn('purpose', Types::STRING, ['length' => 100]);
        $table->addColumn('text_version', Types::STRING, ['length' => 64]);
        $table->addColumn('given_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('withdrawn_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $table->addIndex(['user_id', 'purpose'], 'consent_record_user');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('consent_record');
    }
}
