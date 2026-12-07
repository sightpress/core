<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Search;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Search\Analysis\TextAnalyzers;
use SightPress\Core\Search\DatabaseSearchBackend;
use SightPress\Core\Search\Migrations\Version20261207100000;
use SightPress\Core\Search\Migrations\Version20261207100100;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Module\Search\SearchDocument;
use SightPress\Module\Search\SearchQuery;

#[CoversClass(Version20261207100000::class)]
#[CoversClass(Version20261207100100::class)]
#[UsesNamespace('SightPress\Core')]
final class SearchWordHeadMigrationTest extends TestCase
{
    public function testTheWordsAlreadyIndexedGetTheirHeadAndStillFindLongerWords(): void
    {
        $database = new CoreSiteDatabase(migrate: false);
        $database->migrate(Version20261207100000::class);
        $connection = $database->connection;
        $backend = new DatabaseSearchBackend($connection, new TextAnalyzers(), new FixedClock());
        $backend->index(new SearchDocument('page', '1', 'en-GB', '/one', 'Accessibility statement', new DateTimeImmutable('2026-11-01 09:00:00 UTC')));
        $backend->index(new SearchDocument('page', '2', 'en-GB', '/two', 'Ação social', new DateTimeImmutable('2026-11-01 09:00:00 UTC')));
        $connection->executeStatement("UPDATE search_word SET head = ''");

        $database->migrate();

        self::assertSame(
            ['acao' => 'ac', 'accessibility' => 'ac', 'social' => 'so', 'statement' => 'st'],
            array_column($connection->fetchAllAssociative('SELECT word, head FROM search_word ORDER BY word'), 'head', 'word'),
        );
        self::assertSame(1, $backend->query(new SearchQuery('accessib', 'en-GB'))->total);
    }
}
