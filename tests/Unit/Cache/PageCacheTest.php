<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Monolog\Logger;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CachedPage;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\PageCache;
use SightPress\Core\Http\AcceptNegotiator;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(PageCache::class)]
#[UsesClass(CachedPage::class)]
#[UsesClass(CachePools::class)]
#[UsesClass(AcceptNegotiator::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure')]
final class PageCacheTest extends TestCase
{
    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testAnAnonymousGetOrHeadHasAKeyByAddressAndFormat(): void
    {
        $cache = $this->cache();
        $site = SiteFixture::site();
        $key = $cache->keyFor(new ServerRequest('GET', 'https://example.org/about'), $site);

        self::assertNotNull($key);
        self::assertSame($key, $cache->keyFor(new ServerRequest('HEAD', 'https://EXAMPLE.org/about'), $site));
        self::assertSame($key, $cache->keyFor(new ServerRequest('GET', 'https://example.org/about?utm_source=news&fbclid=x')->withQueryParams(['utm_source' => 'news', 'fbclid' => 'x']), $site), 'marketing parameters are read by analytics only');
        self::assertSame($key, $cache->keyFor(new ServerRequest('GET', 'https://example.org/about')->withCookieParams(['_ga' => '1']), $site), 'cookies of others don’t matter');
        $others = [
            $cache->keyFor(new ServerRequest('GET', 'http://example.org/about'), $site),
            $cache->keyFor(new ServerRequest('GET', 'https://example.org:8443/about'), $site),
            $cache->keyFor(new ServerRequest('GET', 'https://example.org/About'), $site),
            $cache->keyFor(new ServerRequest('GET', 'https://example.org/about', ['Accept' => 'text/markdown']), $site),
            $cache->keyFor(new ServerRequest('GET', 'https://example.org/about', ['Accept' => 'application/json']), $site),
            // Markdown for a page, JSON for an error page: one header, a format of its own (H-1.9).
            $cache->keyFor(new ServerRequest('GET', 'https://example.org/about', ['Accept' => 'text/markdown;q=0.5, application/json']), $site),
            $cache->keyFor(new ServerRequest('GET', 'https://example.org/about'), SiteFixture::site('other')),
            $this->cache(version: 'next')->keyFor(new ServerRequest('GET', 'https://example.org/about'), $site),
        ];
        self::assertCount(9, array_unique([$key, ...$others]));
        self::assertNotContains(null, $others);
    }

    /**
     * @return iterable<string, array{ServerRequest}>
     */
    public static function uncached(): iterable
    {
        yield 'a form sent' => [new ServerRequest('POST', 'https://example.org/contact')];
        yield 'a session' => [new ServerRequest('GET', 'https://example.org/about')->withCookieParams(['__Host-sightpress_session' => 'x'])];
        yield 'kept signed in' => [new ServerRequest('GET', 'https://example.org/about')->withCookieParams(['sightpress_remember' => 'x'])];
        yield 'a query the page reads' => [new ServerRequest('GET', 'https://example.org/search?q=x')->withQueryParams(['q' => 'x'])];
        yield 'a page of a list' => [new ServerRequest('GET', 'https://example.org/news?page=2')->withQueryParams(['utm_medium' => 'x', 'page' => '2'])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uncached')]
    public function testNothingPersonalOrAskedWithAQueryHasAKey(ServerRequest $request): void
    {
        self::assertNull($this->cache()->keyFor($request, SiteFixture::site()));
    }

    public function testWhenTheCacheIsOffNothingHasAKey(): void
    {
        $cache = new PageCache(new CachePools(new TenantCache(enabled: false), $this->directory->path, new Logger('test')), new TenantCache(enabled: false), new AcceptNegotiator());

        self::assertNull($cache->keyFor(new ServerRequest('GET', 'https://example.org/'), SiteFixture::site()));
    }

    public function testKeepsAPageForTheSiteUntilItsTagIsPurged(): void
    {
        $pools = new CachePools(new TenantCache(store: TenantCache::FILES, ttl: 60), $this->directory->path, new Logger('test'));
        $cache = new PageCache($pools, new TenantCache(store: TenantCache::FILES, ttl: 60), new AcceptNegotiator());
        $site = SiteFixture::site();
        $page = new CachedPage(200, ['Content-Type' => ['text/html']], 'Hi', ['page:3']);

        self::assertNull($cache->fetch($site, new ArrayContainer(), 'k'));
        $cache->keep($site, new ArrayContainer(), 'k', $page);
        self::assertEquals($page, $cache->fetch($site, new ArrayContainer(), 'k'));
        self::assertNull($cache->fetch(SiteFixture::site('other'), new ArrayContainer(), 'k'));

        $pools->pool($site, new ArrayContainer(), CachePools::PAGE)->invalidateTags(CachePools::tags(['page:3']));
        self::assertNull($cache->fetch($site, new ArrayContainer(), 'k'));
        $cache->keep($site, new ArrayContainer(), 'k', $page);
        $pools->pool($site, new ArrayContainer(), CachePools::PAGE)->invalidateTags(CachePools::tags([CachePools::SITE_TAG]));
        self::assertNull($cache->fetch($site, new ArrayContainer(), 'k'));
    }

    public function testTheVersionFollowsTheTenantsConfigFilesAndTheModulesLoaded(): void
    {
        $file = $this->directory->path . '/tenant.php';
        file_put_contents($file, '<?php return [];');
        $request = new ServerRequest('GET', 'https://example.org/');
        $before = $this->cache(files: [$file, $this->directory->path . '/missing.php'])->keyFor($request, SiteFixture::site());
        file_put_contents($file, "<?php return ['modules' => ['locked' => ['acme.events' => false]]];");

        self::assertNotSame($before, $this->cache(files: [$file, $this->directory->path . '/missing.php'])->keyFor($request, SiteFixture::site()), 'a change within the same second counts');
        self::assertNotSame(
            $this->cache(modules: ['page'])->keyFor($request, SiteFixture::site()),
            $this->cache(modules: ['page', 'acme.events'])->keyFor($request, SiteFixture::site()),
        );
    }

    /**
     * @param list<string> $files
     * @param list<string> $modules
     */
    private function cache(?string $version = null, array $files = [], array $modules = []): PageCache
    {
        return new PageCache(new CachePools(new TenantCache(store: TenantCache::FILES), $this->directory->path, new Logger('test')), new TenantCache(store: TenantCache::FILES), new AcceptNegotiator(), $files, $modules, $version);
    }
}
