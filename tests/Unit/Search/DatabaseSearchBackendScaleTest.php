<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Search;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Search\Analysis\TextAnalyzers;
use SightPress\Core\Search\DatabaseSearchBackend;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Module\Search\SearchDocument;
use SightPress\Module\Search\SearchHit;
use SightPress\Module\Search\SearchQuery;
use SightPress\Module\Search\SearchVisibility;

/**
 * The paths the back-end takes for speed on a large index (H-2.5): what a few documents need for scoring is looked
 * up by id, what many need is read for the whole locale, and a time stored in an unexpected form is still read.
 */
#[CoversClass(DatabaseSearchBackend::class)]
#[UsesNamespace('SightPress\Core\Search')]
#[UsesNamespace('SightPress\Core')]
final class DatabaseSearchBackendScaleTest extends TestCase
{
    private CoreSiteDatabase $database;

    private DatabaseSearchBackend $backend;

    protected function setUp(): void
    {
        $this->database = new CoreSiteDatabase();
        $this->backend = new DatabaseSearchBackend($this->database->connection, new TextAnalyzers(), new FixedClock());
    }

    public function testARareWordAndACommonWordFindTheSameDocumentsEitherWay(): void
    {
        for ($i = 1; $i <= 16; ++$i) {
            $this->backend->index(self::document((string) $i, 'Garden notes ' . $i, $i === 3 ? 'The orchard by the river' : 'Beds and paths'));
        }
        $this->backend->index(self::document('17', 'Orchard for members', '', SearchVisibility::Members));
        $this->backend->index(self::document('18', 'Orchard in Portuguese', '', locale: 'pt-PT'));

        // One document of 17 in English has the word: its scoring data is looked up by id.
        self::assertSame(['3'], self::refs($this->backend->query(new SearchQuery('orchard', 'en-GB'))->hits));
        self::assertSame(['17', '3'], self::refs($this->backend->query(new SearchQuery('orchard', 'en-GB', true))->hits));
        // Every document has this one: the locale's documents are read in one go.
        $common = $this->backend->query(new SearchQuery('garden', 'en-GB', false, 1, 20));
        self::assertSame(16, $common->total);
        self::assertSame(array_map(strval(...), range(1, 16)), self::refs($common->hits), 'same score and time: the order they were indexed in');
    }

    public function testATimeStoredInAnotherFormIsStillRead(): void
    {
        $this->backend->index(self::document('1', 'River walks', '', updated: new DateTimeImmutable('2026-01-01 09:00:00 UTC')));
        $this->backend->index(self::document('2', 'River walks', '', updated: new DateTimeImmutable('2026-01-01 09:00:00 UTC')));
        $this->database->connection->executeStatement("UPDATE search_document SET updated_at = '2026-11-10T09:00:00' WHERE ref = '2'");

        // The newer one gets the bigger boost.
        self::assertSame(['2', '1'], self::refs($this->backend->query(new SearchQuery('river', 'en-GB'))->hits));
    }

    private static function document(string $ref, string $title, string $body, SearchVisibility $visibility = SearchVisibility::Public, string $locale = 'en-GB', ?DateTimeImmutable $updated = null): SearchDocument
    {
        return new SearchDocument('page', $ref, $locale, '/page-' . $ref, $title, $updated ?? new DateTimeImmutable('2026-11-01 09:00:00 UTC'), '', $body, [], $visibility);
    }

    /**
     * @param list<SearchHit> $hits
     *
     * @return list<string>
     */
    private static function refs(array $hits): array
    {
        return array_map(static fn (SearchHit $hit): string => $hit->document->ref, $hits);
    }
}
