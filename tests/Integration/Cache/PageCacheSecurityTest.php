<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Cache;

use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Cache\SitePageCachePurger;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * The page cache's security review (H-1.9, ADR-0108): web cache poisoning through headers that aren't in the key,
 * web cache deception through addresses that look like files, user-specific responses, sites of one tenant sharing a
 * cache, and the signed form token on a cached contact page.
 *
 * Every case sends the attack first, then the request a normal visitor sends, and checks that the visitor gets the
 * page a fresh render gives (nonce aside) and that no answer of a cacheable route carries `Set-Cookie`.
 */
#[CoversNothing]
final class PageCacheSecurityTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private const string MARKER = 'attacker-h19';

    private ?KernelSite $site = null;

    protected function tearDown(): void
    {
        $this->site?->remove();
    }

    public function testForwardedHostAndRewriteHeadersAreNeitherTrustedNorKept(): void
    {
        $this->build();
        foreach (['/', '/about', '/about.md', '/sitemap.xml', '/llms.txt', '/robots.txt', '/no-such-page'] as $path) {
            $attack = $this->visitor()->request('GET', $path, headers: [
                'X-Forwarded-Host' => self::MARKER . '.example',
                'X-Forwarded-Server' => self::MARKER . '.example',
                'X-Host' => self::MARKER . '.example',
                'Forwarded' => 'host=' . self::MARKER . '.example;proto=http',
                'X-Forwarded-Port' => '8443',
                'X-Forwarded-Prefix' => '/' . self::MARKER,
                'X-Original-URL' => '/account',
                'X-Rewrite-URL' => '/account',
            ]);
            self::assertStringNotContainsString(self::MARKER, self::text($attack), $path . ': the forwarded headers aren\'t trusted');

            $this->assertTheVisitorGetsAFreshPage($path);
        }
    }

    /**
     * The request creator may take the scheme from `X-Forwarded-Proto` (which proxies may say it is H-1.4's). The
     * scheme is in the key, so a page rendered for another scheme is only ever answered to requests for that scheme,
     * whether the header is trusted or not.
     */
    public function testAForwardedSchemeNeverReachesVisitorsOfTheOtherScheme(): void
    {
        $this->build();
        foreach (['/', '/about', '/sitemap.xml', '/no-such-page', '/about/'] as $path) {
            $this->site()->kernel->handle($this->fromServer($path, ['HTTP_X_FORWARDED_PROTO' => 'http']));
            $this->site()->kernel->terminate();

            $normal = $this->site()->kernel->handle($this->fromServer($path));
            $this->site()->kernel->terminate();
            $fresh = $this->rendered($path);

            self::assertStringNotContainsString('http://example.org', self::text($normal), $path);
            self::assertSame(self::normalised($fresh), self::normalised($normal), $path);
            self::assertFalse($normal->hasHeader('Set-Cookie'), $path);
        }
    }

    public function testAcceptLanguageOnASingleLanguageSiteChangesNothing(): void
    {
        $this->build();
        foreach (['/', '/about', '/no-such-page'] as $path) {
            $this->visitor()->request('GET', $path, headers: ['Accept-Language' => 'pt-PT, pt;q=0.9, fr;q=0.5']);

            $normal = $this->assertTheVisitorGetsAFreshPage($path, ['Accept-Language' => 'en-GB']);
            self::assertStringContainsString('lang="en-GB"', self::text($normal), $path);
        }
    }

    public function testTheHomePageOfASiteInSeveralLanguagesIsNeverKeptForOneLanguage(): void
    {
        $this->build(['en-GB', 'pt-PT']);
        $editor = Services::get($this->site()->container(), PageEditor::class);
        $home = Services::get($this->site()->container(), PageRepository::class)->findByPath('en-GB', 'home')?->page() ?? throw new \LogicException('home');
        $editor->translate($home, 'pt-PT', 'en-GB');
        $editor->publishTranslation($home, 'pt-PT', true);
        Services::get($this->site()->container(), PageRepository::class)->flush();
        $this->purge();

        // A visitor coming from a page of the site gets the default language's home page, whatever they prefer.
        $fromSite = $this->visitor()->request('GET', '/', headers: ['Accept-Language' => 'pt-PT', 'Referer' => 'https://example.org/about']);
        self::assertSame(200, $fromSite->getStatusCode());
        $english = $this->visitor()->request('GET', '/', headers: ['Accept-Language' => 'en-GB']);
        self::assertSame(200, $english->getStatusCode());

        $portuguese = $this->visitor()->request('GET', '/', headers: ['Accept-Language' => 'pt-PT']);
        self::assertSame(302, $portuguese->getStatusCode(), 'a Portuguese speaker is still sent to their language');
        self::assertSame('https://example.org/pt-pt', $portuguese->getHeaderLine('Location'));
        self::assertFalse($portuguese->hasHeader('Set-Cookie'));
    }

    public function testAMethodOverrideNeverFillsTheCache(): void
    {
        $this->build();
        foreach (['X-HTTP-Method-Override', 'X-HTTP-Method', 'X-Method-Override'] as $header) {
            $this->visitor()->request('GET', '/about', headers: [$header => 'POST']);
            $this->visitor()->request('POST', '/about', ['_METHOD' => 'GET'], [$header => 'GET', 'Origin' => 'https://example.org']);
            $this->visitor()->request('GET', '/about', ['_METHOD' => 'POST']);

            $this->assertTheVisitorGetsAFreshPage('/about');
        }
    }

    public function testAHeadRequestKeepsTheWholePageForTheNextVisitor(): void
    {
        $this->build();
        foreach (['/about', '/sitemap.xml', '/no-such-page'] as $path) {
            $head = $this->visitor()->request('HEAD', $path);
            self::assertSame('', (string) $head->getBody(), $path . ': a HEAD answer has no body');

            $normal = $this->assertTheVisitorGetsAFreshPage($path);
            self::assertNotSame('', (string) $normal->getBody(), $path);
        }
    }

    /**
     * The format is in the key; an `Accept` that asks for Markdown and JSON at once must not leave a JSON error page
     * where Markdown readers look.
     */
    public function testAnAcceptHeaderOfSeveralFormatsGetsItsOwnEntry(): void
    {
        $this->build();
        foreach (['/about', '/no-such-page'] as $path) {
            foreach (['text/markdown;q=0.5, application/json', 'application/json, text/html;q=0.5', 'text/plain', '*/*'] as $accept) {
                $this->visitor()->request('GET', $path, headers: ['Accept' => $accept]);
            }

            foreach (['text/markdown', 'application/json', 'text/html'] as $accept) {
                $this->assertTheVisitorGetsAFreshPage($path, ['Accept' => $accept]);
            }
            $this->assertTheVisitorGetsAFreshPage($path);
        }
    }

    /**
     * Marketing parameters are left out of the key (analytics reads them), so nothing kept may carry them: a
     * redirect would send every later visitor on with the attacker's parameters.
     */
    public function testMarketingParametersNeverReachAnotherVisitor(): void
    {
        $this->build();
        $query = '?utm_source=' . self::MARKER . '&utm_campaign=%22%3E%3Cscript%3E&gclid=' . self::MARKER;
        foreach (['/about', '/about/', '/About', '/en-gb/about', '/about.md', '/home', '/no-such-page', '/sitemap.xml', '/llms.txt'] as $path) {
            $attack = $this->visitor()->request('GET', $path . $query);
            self::assertStringNotContainsString('<script>', self::text($attack), $path);

            $normal = $this->assertTheVisitorGetsAFreshPage($path);
            self::assertStringNotContainsString(self::MARKER, self::text($normal), $path);

            // And the other way round: a visitor from a campaign keeps their parameters through a kept redirect.
            $campaign = $this->visitor()->request('GET', $path . '?utm_source=newsletter');
            self::assertSame(self::normalised($this->rendered($path . '?utm_source=newsletter')), self::normalised($campaign), $path);
        }
    }

    /**
     * Web cache deception: a signed-in person tricked into opening an address that looks like a file. Their requests
     * never fill the cache, and nothing personal is ever marked `public` for a cache in front.
     */
    public function testAddressesThatLookLikeFilesNeverKeepAnythingPersonal(): void
    {
        $this->build();
        $editor = $this->signedIn();
        $paths = [
            '/account/profile.css', '/account/x.js', '/account.css', '/account;.css', '/account;jsessionid=1',
            '/account%2Fprofile.css', '/account/%2E%2E/about', '/account/.', '/account.', '/about.', '/about;x=1',
            '/about%2F', '/about/.css', '/admin/pages.css', '/account/data/download.md', '/about.md.css',
        ];
        foreach ($paths as $path) {
            $theirs = $editor->request('GET', $path);
            self::assertStringNotContainsString('public', $theirs->getHeaderLine('Cache-Control'), $path . ': a signed-in answer is never public');

            $normal = $this->assertTheVisitorGetsAFreshPage($path);
            self::assertStringNotContainsString('ada@example.org', self::text($normal), $path);
            self::assertStringNotContainsString('Lovelace', self::text($normal), $path);
            self::assertStringNotContainsString('Edit this page', self::text($normal), $path);
        }
        // The pages themselves, opened by the editor first.
        foreach (['/', '/about', '/about.md', '/llms.txt'] as $path) {
            $editor->request('GET', $path);
            self::assertStringNotContainsString('Lovelace', self::text($this->assertTheVisitorGetsAFreshPage($path)), $path);
        }
    }

    public function testAHostWithATrailingDotOrAnotherCaseIsKeptApart(): void
    {
        $this->build();
        foreach (['https://example.org.', 'https://EXAMPLE.org', 'https://example.org:443', 'https://example.org:8443'] as $origin) {
            new Browser($this->site()->kernel, $origin)->request('GET', '/about');

            $this->assertTheVisitorGetsAFreshPage('/about');
        }
    }

    /**
     * A response that sets a cookie, holds a session's CSRF token or shows what a form's last submission left is
     * never kept, and no cached answer sets a cookie.
     */
    public function testNothingUserSpecificIsEverKept(): void
    {
        $this->build();
        $this->contactPage();
        // A stale session cookie: the answer expires it, so it can't be kept.
        $stale = $this->visitor();
        $stale->cookies['__Host-sightpress_session'] = str_repeat('a', 43);
        $expired = $stale->request('GET', '/about');
        self::assertStringContainsString('Max-Age=0', $expired->getHeaderLine('Set-Cookie'));
        $this->assertTheVisitorGetsAFreshPage('/about');

        // A visitor whose form came back with errors: their page shows them, nobody else's does.
        $sender = $this->visitor();
        $page = self::text($sender->request('GET', '/contact'));
        $fields = self::hidden($page) + ['name' => self::MARKER, 'email' => 'not an address', 'message' => ''];
        $sent = $sender->request('POST', '/contact-form', $fields, ['Origin' => 'https://example.org', 'Sec-Fetch-Site' => 'same-origin']);
        self::assertSame(303, $sent->getStatusCode());
        $theirs = $sender->request('GET', '/contact');
        self::assertStringContainsString(self::MARKER, self::text($theirs), 'the sender sees what they typed');
        self::assertStringNotContainsString('public', $theirs->getHeaderLine('Cache-Control'));

        $normal = $this->assertTheVisitorGetsAFreshPage('/contact');
        self::assertStringNotContainsString(self::MARKER, self::text($normal));

        // Every page a visitor can get from the cache: no session token, no cookie.
        foreach (['/', '/about', '/contact', '/about.md', '/sitemap.xml', '/llms.txt', '/llms-full.txt', '/robots.txt', '/no-such-page'] as $path) {
            $visitor = $this->visitor();
            $visitor->request('GET', $path);
            $hit = $visitor->request('GET', $path);
            self::assertFalse($hit->hasHeader('Set-Cookie'), $path);
            self::assertStringNotContainsString('name="csrf_', self::text($hit), $path . ': no session token');
            self::assertSame([], $visitor->cookies, $path);
        }
        // Pages with a session's form are never answered from the cache.
        $first = $this->visitor()->request('GET', '/login');
        $second = $this->visitor()->request('GET', '/login');
        self::assertNotSame(self::csrf(self::text($first)), self::csrf(self::text($second)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stores(): iterable
    {
        yield 'files' => ['files'];
        yield 'database' => ['database'];
    }

    #[DataProvider('stores')]
    public function testSitesOfOneTenantNeverShareAnEntry(string $store): void
    {
        $this->build(tenant: ['cache' => ['store' => $store]], otherSites: ['other' => 'other.example']);
        foreach (['demo' => 'Our museum', 'other' => 'Our library'] as $slug => $title) {
            $editor = Services::get($this->site()->container($slug), PageEditor::class);
            if ($slug === 'other') {
                $editor->create('en-GB', new PageContent('Library', 'home', 'Welcome.', null))->changeState(PageState::Published, new DateTimeImmutable());
            }
            $editor->create('en-GB', new PageContent($title, 'about-us', 'Who we are.', null))->changeState(PageState::Published, new DateTimeImmutable());
            Services::get($this->site()->container($slug), PageRepository::class)->flush();
        }
        $this->purge('demo');
        $this->purge('other');
        $museum = $this->visitor();
        $library = new Browser($this->site()->kernel, 'https://other.example');

        foreach (['/about-us', '/sitemap.xml', '/llms.txt', '/no-such-page'] as $path) {
            $museum->request('GET', $path);
            // The other site's host with the museum's path, scheme and format: the same key but for the site.
            $other = $library->request('GET', $path);
            self::assertStringNotContainsString('Our museum', self::text($other), $path);
            self::assertStringNotContainsString('example.org/', self::text($other), $path);
            self::assertSame(self::normalised($this->rendered($path, 'other')), self::normalised($library->request('GET', $path)), $path);
        }
        self::assertStringContainsString('Our library', self::text($library->request('GET', '/about-us')));
        self::assertStringContainsString('Our museum', self::text($museum->request('GET', '/about-us')));

        // Purging one site leaves the other's pages where they are, and the other way round.
        Services::get($this->site()->container('other'), PageEditor::class)->save(
            Services::get($this->site()->container('other'), PageRepository::class)->findByPath('en-GB', 'about-us')?->page() ?? throw new \LogicException('about-us'),
            'en-GB',
            new PageContent('Our new library', 'about-us', 'Who we are.', null),
        );
        self::assertStringContainsString('Our new library', self::text($library->request('GET', '/about-us')));
        self::assertStringContainsString('Our museum', self::text($museum->request('GET', '/about-us')));
    }

    /**
     * The contact form's token is signed for the site and the form, not for a visitor (gap 6): a cached page's token
     * works for anyone who gets the page, and for nobody on another site.
     */
    public function testTheTokenOfACachedContactPageWorksForEveryVisitorAndOnlyOnItsSite(): void
    {
        $this->build(otherSites: ['other' => 'other.example']);
        $this->contactPage();
        $this->contactPage('other');
        $first = $this->visitor()->request('GET', '/contact');
        $cached = $this->visitor()->request('GET', '/contact');
        self::assertSame(self::normalised($first), self::normalised($cached));
        self::assertFalse($cached->hasHeader('Set-Cookie'));
        $fields = self::hidden(self::text($cached));
        self::assertArrayHasKey('form_token', $fields);

        // The same token, from two visitors who never had a cookie.
        foreach (['Ada', 'Grace'] as $name) {
            $visitor = $this->visitor();
            $sent = $visitor->request('POST', '/contact-form', $fields + ['name' => $name, 'email' => strtolower($name) . '@example.org', 'message' => 'Hello'], ['Origin' => 'https://example.org', 'Sec-Fetch-Site' => 'same-origin']);
            self::assertSame(303, $sent->getStatusCode(), $name);
        }

        // Not on the other site of the tenant, even with the same form.
        $other = new Browser($this->site()->kernel, 'https://other.example');
        $refused = $other->request('POST', '/contact-form', $fields + ['name' => 'Eve', 'email' => 'eve@example.org', 'message' => 'Hello'], ['Origin' => 'https://other.example', 'Sec-Fetch-Site' => 'same-origin']);
        self::assertSame(403, $refused->getStatusCode());

        // The visitors who sent the form see "thank you"; the next visitor still gets the form, as a fresh render.
        $normal = $this->assertTheVisitorGetsAFreshPage('/contact');
        self::assertStringNotContainsString('Thank you', self::text($normal));
        self::assertStringContainsString('name="form_token"', self::text($normal));
    }

    /**
     * Sends the request a normal visitor sends and checks it is what a fresh render gives, with no cookie set.
     *
     * @param array<string, string> $headers
     */
    private function assertTheVisitorGetsAFreshPage(string $path, array $headers = [], string $slug = 'demo'): ResponseInterface
    {
        $origin = $slug === 'demo' ? 'https://example.org' : 'https://other.example';
        $normal = new Browser($this->site()->kernel, $origin)->request('GET', $path, headers: $headers);
        $fresh = $this->rendered($path, $slug, $headers);

        self::assertSame(self::normalised($fresh), self::normalised($normal), $path . ' ' . json_encode($headers) . ': the visitor gets the page a fresh render gives');
        self::assertFalse($normal->hasHeader('Set-Cookie'), $path . ': no cookie');
        self::assertFalse($fresh->hasHeader('Set-Cookie'), $path . ': no cookie');

        return $normal;
    }

    /**
     * @param list<string>          $locales
     * @param array<string, mixed>  $tenant
     * @param array<string, string> $otherSites
     */
    private function build(array $locales = ['en-GB'], array $tenant = [], array $otherSites = []): void
    {
        $this->site = new KernelSite('page_cache_security', locales: $locales, tenant: $tenant, otherSites: $otherSites);
        $editor = Services::get($this->site->container(), PageEditor::class);
        $now = new DateTimeImmutable();
        $editor->create('en-GB', new PageContent('Home', 'home', 'Welcome.', 'The home page.'))->changeState(PageState::Published, $now);
        $editor->create('en-GB', new PageContent('About us', 'about', 'Who we are.', 'About the museum.', [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>We open at ten.</p>']],
        ]))->changeState(PageState::Published, $now);
        Services::get($this->site->container(), PageRepository::class)->flush();
        $this->purge();
    }

    private function site(): KernelSite
    {
        return $this->site ?? throw new \LogicException('No site.');
    }

    private function contactPage(string $slug = 'demo'): void
    {
        $container = $this->site()->container($slug);
        Services::get($container, PageEditor::class)
            ->create('en-GB', new PageContent('Contact', 'contact', null, null, [['type' => 'contact_form', 'version' => 1, 'data' => ['recipient' => 'office@example.org']]]))
            ->changeState(PageState::Published, new DateTimeImmutable());
        Services::get($container, PageRepository::class)->flush();
        $this->purge($slug);
    }

    private function visitor(): Browser
    {
        return new Browser($this->site()->kernel, 'https://example.org');
    }

    /**
     * The page rendered with an empty page cache, as the next visitor after a purge gets it.
     *
     * @param array<string, string> $headers
     */
    private function rendered(string $path, string $slug = 'demo', array $headers = []): ResponseInterface
    {
        $this->purge($slug);

        return new Browser($this->site()->kernel, $slug === 'demo' ? 'https://example.org' : 'https://other.example')->request('GET', $path, headers: $headers);
    }

    private function purge(string $slug = 'demo'): void
    {
        Services::get($this->site()->container($slug), SitePageCachePurger::class)->purgeSite();
        Services::get($this->site()->kernel->container(), SiteContainerFactory::class)->evict($slug);
    }

    /**
     * A request as PHP-FPM gives it to the kernel ({@see \SightPress\Core\Kernel::run()}): over HTTPS on port 443.
     *
     * @param array<string, string> $server
     */
    private function fromServer(string $path, array $server = []): \Psr\Http\Message\ServerRequestInterface
    {
        $server += [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
            'HTTP_HOST' => 'example.org',
            'REMOTE_ADDR' => '192.0.2.30',
        ];
        $factory = new Psr17Factory();
        $creator = new ServerRequestCreator($factory, $factory, $factory, $factory);

        return $creator->fromArrays($server, ServerRequestCreator::getHeadersFromServer($server));
    }

    private function signedIn(): Browser
    {
        $container = $this->site()->container();
        $now = new DateTimeImmutable();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('editor') ?? throw new \LogicException('editor'));
        $browser = $this->visitor();
        $browser->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);
        self::assertNotSame([], $browser->cookies, 'signed in');

        return $browser;
    }

    /**
     * @return array<string, string>
     */
    private static function hidden(string $html): array
    {
        preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', $html, $hidden, PREG_SET_ORDER);
        $fields = [];
        foreach ($hidden as [, $name, $value]) {
            $fields[$name] = html_entity_decode($value);
        }

        return $fields;
    }

    private static function csrf(string $html): string
    {
        return preg_match('/name="csrf_value" value="([^"]+)"/', $html, $match) === 1 ? $match[1] : '';
    }

    private static function text(ResponseInterface $response): string
    {
        return json_encode($response->getHeaders()) . "\n" . $response->getBody();
    }

    private static function nonce(ResponseInterface $response): string
    {
        return preg_match("/'nonce-([^']+)'/", $response->getHeaderLine('Content-Security-Policy'), $match) === 1 ? $match[1] : '';
    }

    /**
     * The response with its nonce taken out: the only thing two answers of the same page may differ in.
     */
    private static function normalised(ResponseInterface $response): string
    {
        $nonce = self::nonce($response);
        $headers = $response->getHeaders();
        unset($headers['Content-Security-Policy']);
        ksort($headers);
        $text = $response->getStatusCode() . "\n" . json_encode($headers) . "\n" . $response->getBody();

        return $nonce === '' ? $text : str_replace($nonce, '{nonce}', $text);
    }
}
