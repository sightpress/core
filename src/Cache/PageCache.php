<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Composer\InstalledVersions;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Http\AcceptNegotiator;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantCache;

/**
 * The full-page cache of public pages (H-2.1, ADR-0096): which requests may be answered from it, under which key,
 * and reading and keeping pages in the site's `page` pool ({@see CachePools}).
 *
 * Only `GET` and `HEAD` requests without a SightPress cookie (session or "keep me signed in") and without a query
 * string, apart from marketing parameters no page reads (`utm_*`, `ref`, `gclid`, …), have a key. The key is the site, the
 * scheme, the host, the path, the format the request asks for (HTML, Markdown or JSON) and the version of what is
 * installed, so an update never shows pages rendered by the code before it. It is not the visitor's language: a
 * page's language is in its path (D54).
 */
final class PageCache
{
    /**
     * Query parameters that only analytics reads (campaigns, `ref`, ad click ids): they never change a page, so they
     * don't change the key, and analytics still reads them from the request (H-2.2).
     */
    private const string IGNORED_QUERY = '/^(?:utm_[a-z_]+|ref|gclid|dclid|gbraid|wbraid|fbclid|msclkid|mc_cid|mc_eid)$/';

    /**
     * SightPress's own cookies (the session, "keep me signed in"): a request with one may be from someone signed in,
     * so it is never answered from the cache. Other cookies (a CDN's, analytics a site added) don't matter.
     */
    private const string PERSONAL_COOKIE = '/^(?:__Host-)?sightpress_/';

    private ?string $version;

    /**
     * @param list<string> $configFiles files whose changes change what pages look like without an update (the tenant
     *                                  config and the site registry): their contents join the version
     * @param list<string> $modules     the modules this process loaded: a module installed or removed changes it
     * @param string|null  $version     the version, when the caller knows it (tests)
     */
    public function __construct(
        private readonly CachePools $pools,
        private readonly TenantCache $config,
        private readonly AcceptNegotiator $negotiator,
        private readonly array $configFiles = [],
        private readonly array $modules = [],
        ?string $version = null,
    ) {
        $this->version = $version;
    }

    /**
     * The key of the page a request asks for, or null when it may not be answered from the cache (or kept in it).
     * A request with marketing parameters has the key of the same address without them, but never fills it
     * ({@see PageCacheMiddleware}).
     */
    public function keyFor(ServerRequestInterface $request, Site $site): ?string
    {
        if (!$this->config->enabled || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }
        foreach (array_keys($request->getCookieParams()) as $cookie) {
            if (preg_match(self::PERSONAL_COOKIE, (string) $cookie) === 1) {
                return null;
            }
        }
        foreach (array_keys($request->getQueryParams()) as $name) {
            if (preg_match(self::IGNORED_QUERY, (string) $name) !== 1) {
                return null;
            }
        }
        $uri = $request->getUri();

        return hash('xxh128', implode("\n", [
            $site->id,
            $uri->getScheme(),
            strtolower($uri->getHost()),
            (string) $uri->getPort(),
            $uri->getPath(),
            $this->format($request),
            $this->version(),
        ]));
    }

    /**
     * The page kept under a key; a store that fails answers a miss (Symfony Cache logs why).
     */
    public function fetch(Site $site, ContainerInterface $container, string $key): ?CachedPage
    {
        $item = $this->pools->pool($site, $container, CachePools::PAGE)->getItem($key);

        return $item->isHit() ? CachedPage::fromArray($item->get()) : null;
    }

    /**
     * Keeps a page for `cache.ttl` seconds at most, with the site's tag and its own.
     */
    public function keep(Site $site, ContainerInterface $container, string $key, CachedPage $page): void
    {
        $pool = $this->pools->pool($site, $container, CachePools::PAGE);
        $pool->save($pool->getItem($key)
            ->set($page->toArray())
            ->expiresAfter($this->config->ttl)
            ->tag(CachePools::tags([CachePools::SITE_TAG, ...$page->tags])));
    }

    /**
     * The version of everything installed (core, themes, modules), of the tenant's config and of the modules loaded,
     * so pages rendered before an update, a config change or a module installed or removed are never shown after it.
     */
    private function version(): string
    {
        return $this->version ??= hash('xxh128', serialize([
            array_map(
                static fn (array $set): array => array_map(static fn (array $package): ?string => $package['reference'] ?? $package['version'] ?? null, $set['versions']),
                InstalledVersions::getAllRawData(),
            ),
            array_map(static fn (string $file): string|false => is_file($file) ? hash_file('xxh128', $file) : false, $this->configFiles),
            $this->modules,
        ]));
    }

    /**
     * Both choices `Accept` makes: pages pick Markdown over HTML, error pages JSON over HTML, and one header can ask
     * for both (`text/markdown, application/json` gets a JSON "not found"), so neither may stand for the other (H-1.9).
     */
    private function format(ServerRequestInterface $request): string
    {
        return ($this->negotiator->prefersMarkdown($request) ? 'markdown' : 'html')
            . ($this->negotiator->prefersJson($request) ? '+json' : '');
    }

}
