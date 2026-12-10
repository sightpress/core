<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Cache;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Analytics\AnalyticsStore;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\Queries\QueryCounter;

/**
 * H-2.2: analytics counts a page answered from the page cache exactly as one rendered fresh (path, language,
 * referrer, campaign, bot), records it only after the response is sent, and a hit reads nothing from the database
 * before it is sent (the `files` store), or only the store's own read of its tag versions (the `database` store).
 */
#[CoversNothing]
final class AnalyticsOnCacheHitsTest extends TestCase
{
    private KernelSite $site;

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function visits(): iterable
    {
        yield 'a page' => ['/hours', []];
        yield 'from another site' => ['/hours', ['Referer' => 'https://news.example/story']];
        yield 'from a campaign' => ['/hours?utm_source=newsletter&utm_medium=email', []];
        yield 'from a ref link' => ['/hours?ref=partner', []];
        yield 'in Portuguese' => ['/pt-pt/horario', []];
        yield 'as Markdown' => ['/hours.md', []];
        yield 'by a bot' => ['/hours', ['User-Agent' => 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)']];
        yield 'an address that isn’t there' => ['/no-such-page', []];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('visits')]
    public function testAHitAndAMissRecordTheSameRow(string $path, array $headers): void
    {
        $this->site('files');
        $miss = $this->visit($path, $headers);
        $bare = strtok($path, '?');
        if ($bare !== $path) {
            // A request with marketing parameters never fills the cache (H-1.9): the address without them does.
            $this->visit((string) $bare, $headers);
        }
        $hit = $this->visit($path, $headers);
        $rows = $this->rows();

        self::assertSame($miss->getStatusCode(), $hit->getStatusCode());
        self::assertCount($bare === $path ? 2 : 3, $rows, 'one row each');
        self::assertSame($rows[0], $rows[array_key_last($rows)], 'the hit is recorded as the miss was');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function stores(): iterable
    {
        yield 'files' => ['files', 0];
        yield 'database' => ['database', 1];
    }

    #[DataProvider('stores')]
    public function testAHitReadsNothingBeforeTheResponseButTheStoresOwnTags(string $store, int $queries): void
    {
        $this->site($store);
        $this->visit('/hours');
        // The next request, as PHP-FPM serves it: nothing kept in memory.
        Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
        Services::get($this->site->kernel->container(), CachePools::class)->reset();
        $counter = QueryCounter::attach($this->site->container());

        $response = $this->site->kernel->handle($this->request('/hours'));
        $before = $counter->queries();
        $this->site->kernel->terminate();

        self::assertSame(200, $response->getStatusCode());
        self::assertCount($queries, $before, implode("\n", $before));
        if ($queries === 1) {
            self::assertStringContainsString('cache_tags', $before[0]);
        }
        self::assertNotSame([], array_slice($counter->queries(), count($before)), 'the visit is recorded after the response');
        self::assertCount(2, $this->rows());
    }

    private function site(string $store): void
    {
        $this->site = new KernelSite('analytics_cache_' . $store, locales: ['en-GB', 'pt-PT'], tenant: ['cache' => ['store' => $store]]);
        $editor = Services::get($this->site->container(), PageEditor::class);
        $now = new DateTimeImmutable();
        $editor->create('en-GB', new PageContent('Home', 'home', 'Welcome.'))->changeState(PageState::Published, $now);
        $hours = $editor->create('en-GB', new PageContent('Opening hours', 'hours', 'When we are open.'));
        $hours->changeState(PageState::Published, $now);
        $editor->save($hours, 'pt-PT', new PageContent('Horário', 'horario', 'Quando abrimos.'));
        $editor->publishTranslation($hours, 'pt-PT', true);
        Services::get($this->site->container(), PageRepository::class)->flush();
    }

    /**
     * @param array<string, string> $headers
     */
    private function visit(string $path, array $headers = []): ResponseInterface
    {
        $response = $this->site->kernel->handle($this->request($path, $headers));
        $this->site->kernel->terminate();

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $path, array $headers = []): ServerRequest
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);

        return new ServerRequest('GET', 'https://example.org' . $path, ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', ...$headers], null, '1.1', ['REMOTE_ADDR' => '192.0.2.10'])
            ->withQueryParams($query);
    }

    /**
     * The recorded hits without their ids and times.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $rows = Services::get($this->site->container(), Connection::class)->createQueryBuilder()->select('*')->from(AnalyticsStore::HITS)->orderBy('id')->fetchAllAssociative();

        return array_values(array_map(static fn (array $row): array => array_diff_key($row, ['id' => true, 'occurred_at' => true]), $rows));
    }
}
