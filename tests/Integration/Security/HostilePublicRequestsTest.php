<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Security;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Analytics\AnalyticsStore;
use SightPress\Core\Analytics\Hit;
use SightPress\Core\Analytics\QueryRedactor;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Http\ServerRequestFromGlobals;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleName;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Search\SearchIndex;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Canary;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * H-1.5: hostile values in everything an anonymous visitor sends to the public site — the search query, the headers
 * and address parts analytics reads (`Referer`, `User-Agent`, `utm_*`, `ref`, the path of a page that doesn't exist),
 * `Accept-Language`, `Host` and `X-Forwarded-*`. Every response is a normal one (never a 500), every page and header
 * shows the canary escaped, nothing stored is over its cap, invalid UTF-8 or a control character, and the admin's
 * analytics screens and CSV files show what was stored safely.
 */
#[CoversNothing]
final class HostilePublicRequestsTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private static ?KernelSite $site = null;

    private static int $address = 1;

    public static function setUpBeforeClass(): void
    {
        self::$site = new KernelSite('hostile_public', locales: ['en-GB', 'pt-PT']);
        $container = self::$site->container();
        $editor = Services::get($container, PageEditor::class);
        foreach ([['Home', 'home', 'Welcome to the library.'], ['Opening hours', 'hours', 'When the library is open.']] as [$title, $slug, $summary]) {
            $editor->create('en-GB', new PageContent($title, $slug, $summary))->changeState(PageState::Published, new DateTimeImmutable());
        }
        Services::get($container, PageRepository::class)->flush();
        Services::get($container, SearchIndex::class)->reindex();
        $now = new DateTimeImmutable();
        $user = new User('admin@example.org', 'Ada', 'Admin', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole(RoleName::ADMIN) ?? throw new \LogicException('No admin role'));
    }

    protected function setUp(): void
    {
        self::$site?->forgetRateLimits();
    }

    public static function tearDownAfterClass(): void
    {
        self::$site?->remove();
        self::$site = null;
    }

    #[DataProviderExternal(Canary::class, 'everything')]
    public function testTheSearchQuery(string $value): void
    {
        $this->clearHits();
        foreach (['/search?q=' . rawurlencode($value), '/search?q=' . rawurlencode($value) . '&page=' . rawurlencode($value), '/pt-pt/search?q=' . rawurlencode($value)] as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->getStatusCode(), $path);
            Canary::assertSafeHeaders($response);
            Canary::assertSafeHtml((string) $response->getBody(), $path);
        }
        $nested = $this->send(new ServerRequest('GET', 'https://example.org/search')->withQueryParams(['q' => [$value, ['x' => $value]]]));
        self::assertSame(200, $nested->getStatusCode(), 'a list instead of text');

        foreach ($this->rows(AnalyticsStore::HITS) as $row) {
            Canary::assertStorable(self::text($row['search_query']), QueryRedactor::LENGTH, 'the search query kept for analytics');
        }
    }

    #[DataProviderExternal(Canary::class, 'everything')]
    public function testTheHeadersAndAddressPartsAnalyticsReads(string $value): void
    {
        $this->clearHits();
        $encoded = rawurlencode($value);
        $headers = ['User-Agent' => self::header($value), 'Referer' => self::header($value)];
        $requests = [
            ['/hours?utm_source=' . $encoded . '&utm_medium=' . $encoded . '&utm_campaign=' . $encoded . '&utm_term=' . $encoded . '&utm_content=' . $encoded, $headers],
            ['/hours?ref=' . $encoded, ['Referer' => 'https://' . self::header($value) . '/page']],
            ['/hours', ['Referer' => 'https://search.example/?q=' . $encoded, 'Sec-CH-UA-Mobile' => self::header($value)]],
            ['/' . $encoded, $headers],
            ['/' . $encoded . '/' . $encoded . '.md', $headers],
        ];
        foreach ($requests as [$path, $sent]) {
            $response = $this->get($path, $sent);
            self::assertContains($response->getStatusCode(), [200, 301, 302, 404], $path);
            Canary::assertSafeHeaders($response);
            Canary::assertSafeHtml((string) $response->getBody(), $path);
        }

        $caps = ['path' => Hit::PATH_LENGTH, 'source' => 300, 'device' => 16, 'bot' => 64, 'bot_kind' => 16, 'locale' => 35, 'resource_kind' => 32, 'search_query' => QueryRedactor::LENGTH];
        $rows = $this->rows(AnalyticsStore::HITS);
        self::assertNotSame([], $rows);
        foreach ($rows as $row) {
            foreach ($caps as $column => $cap) {
                Canary::assertStorable(self::text($row[$column]), $cap, 'analytics_hit.' . $column);
            }
        }

        $admin = $this->admin();
        $today = new DateTimeImmutable('now', new \DateTimeZone('Europe/London'));
        $range = '&from=' . $today->modify('-1 day')->format('Y-m-d') . '&to=' . $today->format('Y-m-d');
        $screen = $admin->request('GET', '/admin/analytics?' . substr($range, 1));
        self::assertSame(200, $screen->getStatusCode());
        Canary::assertSafeHtml((string) $screen->getBody(), 'the analytics screen');
        foreach (['sources', 'not-found', 'pages', 'devices', 'languages', 'searches'] as $report) {
            $csv = $admin->request('GET', '/admin/analytics/download?report=' . $report . $range);
            self::assertSame(200, $csv->getStatusCode(), $report);
            Canary::assertSafeHeaders($csv);
            Canary::assertSafeCsv((string) $csv->getBody(), 'the ' . $report . ' report');
        }
    }

    #[DataProviderExternal(Canary::class, 'everything')]
    public function testAcceptLanguage(string $value): void
    {
        foreach ([self::header($value), 'pt-PT;q=0.9, ' . self::header($value), str_repeat('pt-PT;q=0.5, ', 2_000)] as $accept) {
            $response = $this->get('/', ['Accept-Language' => $accept]);
            self::assertContains($response->getStatusCode(), [200, 302], 'Accept-Language: ' . substr($accept, 0, 80));
            Canary::assertSafeHeaders($response);
            Canary::assertSafeHtml((string) $response->getBody(), 'the home page');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownHosts(): iterable
    {
        yield 'another domain' => ['evil.example'];
        yield 'a domain ending in the site\'s' => ['notexample.org'];
        yield 'the site\'s as a sub-domain of another' => ['example.org.evil.example'];
        yield 'user info' => ['example.org@evil.example'];
        yield 'a path' => ['evil.example/example.org'];
        yield 'markup' => ['<spcanary-tag>example.org'];
        yield 'a port out of range' => ['example.org:99999'];
        yield 'an IP address' => ['192.0.2.1'];
        yield 'empty' => [''];
    }

    /**
     * An unknown host never renders a site: a plain 404 that names nothing of any site and carries no session.
     */
    #[DataProvider('unknownHosts')]
    public function testAnUnknownHostNeverRendersASite(string $host): void
    {
        foreach (['/', '/hours', '/search?q=hours', '/sitemap.xml', '/llms.txt', '/login', '/admin'] as $path) {
            $request = ServerRequestFromGlobals::create(['REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'HTTP_HOST' => $host, 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '192.0.2.200'], ['Host' => $host])
                ->withQueryParams(str_contains($path, '?') ? ['q' => 'hours'] : []);
            $response = $this->send($request);
            $body = (string) $response->getBody();

            self::assertSame(404, $response->getStatusCode(), sprintf('%s on %s', $path, $host));
            self::assertSame([], $response->getHeader('Set-Cookie'), 'no session for an unknown host');
            foreach (['Opening hours', 'Welcome to the library', 'example.org', 'evil.example', Canary::MARK] as $text) {
                self::assertStringNotContainsString($text, $body, sprintf('%s on %s', $path, $host));
            }
        }
    }

    /**
     * Without a trusted proxy, forwarding headers change nothing: links, redirects and the canonical address use the
     * host the site was found by. (`X-Forwarded-Proto` is left to the trusted proxies' own tests, ADR-0102.)
     */
    #[DataProviderExternal(Canary::class, 'cases')]
    public function testForwardedHeadersAreIgnored(string $payload): void
    {
        $forwarded = [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Port' => '8443',
            'X-Forwarded-For' => self::header($payload) . ', 192.0.2.1',
            'Forwarded' => 'for="' . self::header($payload) . '";host=evil.example;proto=javascript',
            'X-Original-URL' => '/admin',
            'X-Rewrite-URL' => '/admin',
            'X-Host' => 'evil.example',
        ];
        $server = ['REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'HTTP_HOST' => 'example.org', 'REMOTE_ADDR' => '192.0.2.201'];
        foreach ($forwarded as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        foreach (['/', '/hours', '/HOURS', '/hours.md', '/search', '/pt-pt/search?q=x', '/sitemap.xml', '/robots.txt', '/llms.txt'] as $path) {
            $request = ServerRequestFromGlobals::create($server + ['REQUEST_URI' => $path, 'QUERY_STRING' => (string) parse_url($path, PHP_URL_QUERY)], ['Host' => 'example.org'] + $forwarded);
            parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
            $response = $this->send($request->withQueryParams($query));
            $body = (string) $response->getBody();

            self::assertNotSame(500, $response->getStatusCode(), $path);
            Canary::assertSafeHeaders($response);
            self::assertStringNotContainsString('evil.example', $body . implode("\n", array_map(static fn (array $values): string => implode(', ', $values), $response->getHeaders())), $path);
            self::assertStringNotContainsString('8443', $body, $path);
            if ($path === '/') {
                self::assertStringContainsString('Welcome to the library', $body, 'X-Original-URL and X-Rewrite-URL never route');
            }
            if (str_contains($body, '<html')) {
                Canary::assertSafeHtml($body, $path);
            }
        }
    }

    /**
     * A header value as a client can send it: one line, no control characters but tabs (anything else is refused
     * before the application sees it).
     */
    private static function header(string $value): string
    {
        return substr((string) preg_replace('/[\x00-\x08\x0A-\x1F\x7F]+/', ' ', $value), 0, 8_000);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, string> $headers
     */
    private function get(string $path, array $headers = []): ResponseInterface
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $request = new ServerRequest('GET', 'https://example.org' . $path, ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', ...$headers], null, '1.1', ['REMOTE_ADDR' => '198.51.100.' . (self::$address++ % 250 + 1)]);

        return $this->send($request->withQueryParams($query));
    }

    private function send(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
    {
        $site = self::$site ?? throw new \LogicException('No site');
        if ($request->getServerParams() === [] || !isset($request->getServerParams()['REMOTE_ADDR'])) {
            $request = new ServerRequest($request->getMethod(), $request->getUri(), $request->getHeaders(), null, '1.1', ['REMOTE_ADDR' => '198.51.100.' . (self::$address++ % 250 + 1)])->withQueryParams($request->getQueryParams());
        }
        $response = $site->kernel->handle($request);
        $site->kernel->terminate();

        return $response;
    }

    private function admin(): Browser
    {
        $browser = new Browser((self::$site ?? throw new \LogicException('No site'))->kernel, 'https://example.org');
        self::assertSame(303, $browser->submit('/login', ['email' => 'admin@example.org', 'password' => self::PASSWORD])->getStatusCode());

        return $browser;
    }

    private function clearHits(): void
    {
        $this->connection()->createQueryBuilder()->delete(AnalyticsStore::HITS)->executeStatement();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $table): array
    {
        return $this->connection()->createQueryBuilder()->select('*')->from($table)->executeQuery()->fetchAllAssociative();
    }

    private function connection(): Connection
    {
        return Services::get((self::$site ?? throw new \LogicException('No site'))->container(), Connection::class);
    }
}
