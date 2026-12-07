<?php

declare(strict_types=1);

namespace SightPress\Core\Search\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Infrastructure\Migration\PortableMigration;

/**
 * Search at scale (H-2.5, ADR-0098): indexes that hold everything a search reads, so the database answers from the
 * index alone and never reads the rows (on SQLite that would mean walking each document's body to reach the columns
 * after it):
 *
 * - `search_posting_lookup_idx` (term, document_id, part, frequency) takes the place of (term, document_id): a
 *   query's postings come straight from it;
 * - `search_document_scoring_idx` (locale, visibility, lengths, updated_at, id) takes the place of (locale,
 *   visibility): what scoring needs of a locale's documents, and the average lengths read for every search;
 * - `search_word.head`, the first two characters of the word, and `search_word_head_idx` (locale, head, word, term):
 *   the longer words the last word of a query starts are found by equality on the head, which every engine and
 *   collation can look up in an index (`LIKE 'abc%'` can't use one on SQLite, nor on PostgreSQL outside the C
 *   collation). {@see Version20261207100100} fills it in for the words already there.
 */
final class Version20261207100000 extends PortableMigration
{
    public function getDescription(): string
    {
        return 'Replace the search indexes with ones that cover what a search reads, and add head to search_word.';
    }

    public function up(Schema $schema): void
    {
        $words = $schema->getTable('search_word');
        $words->addColumn('head', Types::STRING, ['length' => 8, 'default' => '']);
        $words->addIndex(['locale', 'head', 'word', 'term'], 'search_word_head_idx');

        $postings = $schema->getTable('search_posting');
        $postings->dropIndex('search_posting_term_idx');
        $postings->addIndex(['term', 'document_id', 'part', 'frequency'], 'search_posting_lookup_idx');

        $documents = $schema->getTable('search_document');
        $documents->dropIndex('search_document_locale_idx');
        $documents->addIndex(['locale', 'visibility', 'title_length', 'summary_length', 'body_length', 'updated_at', 'id'], 'search_document_scoring_idx');
    }

    public function down(Schema $schema): void
    {
        $words = $schema->getTable('search_word');
        $words->dropIndex('search_word_head_idx');
        $words->dropColumn('head');

        $postings = $schema->getTable('search_posting');
        $postings->dropIndex('search_posting_lookup_idx');
        $postings->addIndex(['term', 'document_id'], 'search_posting_term_idx');

        $documents = $schema->getTable('search_document');
        $documents->dropIndex('search_document_scoring_idx');
        $documents->addIndex(['locale', 'visibility'], 'search_document_locale_idx');
    }
}
