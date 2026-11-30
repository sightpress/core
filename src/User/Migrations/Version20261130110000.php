<?php

declare(strict_types=1);

namespace SightPress\Core\User\Migrations;

use Doctrine\DBAL\Schema\Schema;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * Copies the consents to text messages given before they were kept with the version of the text (GD-7, stage-5 gap 8)
 * to `consent_record`. It belongs to the user module because migrations run module by module, in the order of their
 * names: the table (privacy) is there before `users` on a new site, so privacy's own migration can't read `users`.
 */
final class Version20261130110000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Copy the consents to text messages to consent_record.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO consent_record (user_id, purpose, text_version, given_at, withdrawn_at) SELECT id, 'sms.notifications', 'before 0.6.0', sms_consent_at, sms_opt_out_at FROM users WHERE sms_consent_at IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM consent_record WHERE text_version = 'before 0.6.0'");
    }
}
