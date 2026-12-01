<?php

declare(strict_types=1);

namespace SightPress\Core\User\Migrations;

use Doctrine\DBAL\Schema\Schema;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * People who chose Spanish get the Spanish of Spain, the wording they have had so far (ADR-0090): the languages offered
 * are regions now. The site's own languages stay as they are.
 */
final class Version20261201100000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Move the people whose language is Spanish to the Spanish of Spain.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE users SET locale = 'es-ES' WHERE locale = 'es'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE users SET locale = 'es' WHERE locale = 'es-ES'");
    }
}
