<?php

declare(strict_types=1);

namespace SightPress\Core\Search\Migrations;

use Doctrine\DBAL\Schema\Schema;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * Fills in `search_word.head` ({@see Version20261207100000}) for the words indexed before it: the first two characters
 * of each word, as the search back-end writes them for new words.
 */
final class Version20261207100100 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Fill in the head of the words in search_word.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql($this->connection->createQueryBuilder()->update('search_word')->set('head', $this->platform->getSubstringExpression('word', '1', '2'))->getSQL());
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->connection->createQueryBuilder()->update('search_word')->set('head', "''")->getSQL());
    }
}
