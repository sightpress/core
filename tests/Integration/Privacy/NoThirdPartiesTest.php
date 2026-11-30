<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Privacy;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Block\Contract\EmbedProviders;
use SightPress\Core\Contact\ContactForm;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestDatabases;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Module\Privacy\ConsentManager;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * No third parties and no cookies (GD-6, D49), on the demo site in two languages: a visitor who only reads gets no
 * cookie from any page, pages with a contact form included; the form still works, without JavaScript, and only from
 * this site; the Content Security Policy of every kind of page allows the site, its CDN and, for frames only, the
 * providers of the embed block; no page holds anything a browser would load from elsewhere. The cookies that exist are
 * the ones modules declare as strictly necessary, so no consent is asked for.
 */
#[CoversNothing]
final class NoThirdPartiesTest extends TestCase
{
    private const string CDN = 'https://cdn.example.net';

    private TestProject $project;

    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->project = new TestProject();
        $this->command([
            'command' => 'site:create',
            'slug' => 'demo',
            '--domain' => 'demo.example',
            '--db' => TestDatabases::dsn('demo', $this->project->path() . '/sites', create: false),
            '--create-db' => true,
            '--owner-type' => 'organization',
            '--locale' => 'en-GB,pt-PT',
            '--admin-email' => 'ada@example.org',
            '--admin-first-name' => 'Ada',
            '--admin-last-name' => 'Lovelace',
            '--with-demo-content' => true,
        ]);
        $this->kernel = $this->kernel();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testReadingTheSiteSetsNoCookieAndLoadsNothingFromElsewhere(): void
    {
        $paths = $this->paths();
        foreach (['/', '/contact', '/every-block', '/pt-pt', '/pt-pt/contacto'] as $path) {
            self::assertContains($path, $paths);
        }
        $forms = 0;
        foreach ([...$paths, '/search', '/search?q=block', '/pt-pt/search?q=contacto', '/nothing-here', '/sitemap.xml', '/robots.txt', '/llms.txt', '/llms-full.txt', '/every-block.md', '/assets/css/site.css'] as $path) {
            $response = $this->visit($path);
            $html = (string) $response->getBody();
            self::assertLessThan(500, $response->getStatusCode(), $path);
            self::assertSame([], $response->getHeader('Set-Cookie'), $path);
            $forms += (int) str_contains($html, 'action="' . ContactForm::PATH . '"');
            if (str_contains($response->getHeaderLine('Content-Type'), 'text/html')) {
                $this->assertOnlyAllows($response, [], $path);
                $this->assertLoadsOnlyOwnFiles($html, [], $path);
            }
        }
        self::assertGreaterThanOrEqual(3, $forms, 'the contact page in both languages, and every kind of block');
    }

    public function testACdnIsTheOnlyOtherServerAndOnlyForFiles(): void
    {
        $this->command(['command' => 'site:storage:cdn', 'slug' => 'demo', '--url' => self::CDN]);
        $this->kernel = $this->kernel();

        foreach (['/', '/every-block', '/contact', '/search?q=block', '/login'] as $path) {
            $response = $this->visit($path);
            self::assertSame(200, $response->getStatusCode(), $path);
            $this->assertOnlyAllows($response, [self::CDN], $path);
            $this->assertLoadsOnlyOwnFiles((string) $response->getBody(), [self::CDN], $path);
        }
    }

    public function testTheContactFormStillWorksAndOnlyFromThisSite(): void
    {
        $browser = new Browser($this->kernel, 'https://demo.example');
        $page = (string) $browser->request('GET', '/contact')->getBody();
        self::assertSame([], $browser->cookies);
        $fields = $this->fields($page) + ['name' => 'Ada', 'email' => 'ada@example.org', 'message' => 'Hello', ContactForm::HONEYPOT => ''];
        $own = ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://demo.example'];

        self::assertSame(403, $browser->request('POST', ContactForm::PATH, $fields, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example'])->getStatusCode());
        self::assertSame(403, $browser->request('POST', ContactForm::PATH, ['form_token' => '1.x'] + $fields, $own)->getStatusCode());
        self::assertSame([], $browser->cookies, 'a refused form leaves no cookie');

        // What was typed is remembered until the page has shown it, and then the cookie ends.
        self::assertSame(303, $browser->request('POST', ContactForm::PATH, ['email' => 'nope'] + $fields, $own)->getStatusCode());
        self::assertCount(1, $browser->cookies);
        $again = $browser->request('GET', '/contact');
        self::assertStringContainsString('error-summary', (string) $again->getBody());
        self::assertSame('private, no-store', $again->getHeaderLine('Cache-Control'));
        self::assertSame([], $browser->cookies);

        self::assertSame(303, $browser->request('POST', ContactForm::PATH, $this->fields((string) $again->getBody()) + $fields, $own)->getStatusCode());
        $sent = $browser->request('GET', '/contact');
        self::assertStringContainsString('role="status"', (string) $sent->getBody());
        self::assertSame('private, no-store', $sent->getHeaderLine('Cache-Control'));
        self::assertSame([], $browser->cookies);
    }

    public function testNoConsentIsAskedForWhileNoCookieNeedsIt(): void
    {
        $site = Services::get($this->kernel->container(), SiteRepository::class)->find('demo');
        self::assertNotNull($site);
        $container = Services::get($this->kernel->container(), SiteContainerFactory::class)->forSite($site);

        foreach (Services::get($container, \SightPress\Core\Infrastructure\Privacy\PrivacyExtensions::class)->cookies() as $cookie) {
            self::assertTrue($cookie->strictlyNecessary, $cookie->name);
        }
        $consent = Services::get($container, ConsentManager::class);
        self::assertSame([], $consent->purposes());
        self::assertFalse($consent->allows(new ServerRequest('GET', '/'), 'anything.at_all'));
    }

    /**
     * Every public page, from the sitemap and those it lists.
     *
     * @return list<string>
     */
    private function paths(string $sitemap = '/sitemap.xml'): array
    {
        preg_match_all('#<loc>https://demo\.example([^<]*)</loc>#', (string) $this->visit($sitemap)->getBody(), $matches);
        $paths = [];
        foreach ($matches[1] as $path) {
            array_push($paths, ...(str_ends_with($path, '.xml') ? $this->paths($path) : [$path === '' ? '/' : $path]));
        }

        return $paths;
    }

    /**
     * Opens an address as someone who has never been here.
     */
    private function visit(string $path): ResponseInterface
    {
        return new Browser($this->kernel, 'https://demo.example')->request('GET', $path);
    }

    /**
     * @return array<string, string> the contact form's hidden fields
     */
    private function fields(string $html): array
    {
        preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', $html, $hidden, PREG_SET_ORDER);
        $fields = [];
        foreach ($hidden as [, $name, $value]) {
            $fields[$name] = html_entity_decode($value);
        }
        self::assertArrayHasKey('form_token', $fields);

        return $fields;
    }

    /**
     * @param list<string> $cdn
     */
    private function assertOnlyAllows(ResponseInterface $response, array $cdn, string $path): void
    {
        $policy = [];
        foreach (explode('; ', $response->getHeaderLine('Content-Security-Policy')) as $directive) {
            $words = explode(' ', $directive);
            $policy[(string) array_shift($words)] = array_values(array_filter($words, static fn (string $word): bool => preg_match('/^\'(?:nonce-|sha256-|self\'|none\')/', $word) !== 1));
        }
        self::assertArrayHasKey('default-src', $policy, $path);
        if (count($policy) <= 5) {
            // Error pages have a stricter policy of their own.
            self::assertGreaterThanOrEqual(400, $response->getStatusCode(), $path);
            self::assertSame([], array_merge(...array_values($policy)), $path);

            return;
        }
        $frames = EmbedProviders::frameOrigins();
        self::assertSame([
            'default-src' => [],
            'script-src' => [],
            'style-src' => $cdn,
            'img-src' => [...$cdn, 'data:'],
            'font-src' => $cdn,
            'connect-src' => [],
            'media-src' => $cdn,
            'frame-src' => $frames,
            'object-src' => [],
            'base-uri' => [],
            'form-action' => [],
            'frame-ancestors' => [],
            'upgrade-insecure-requests' => [],
        ], $policy, $path);
    }

    /**
     * @param list<string> $allowed
     */
    private function assertLoadsOnlyOwnFiles(string $html, array $allowed, string $path): void
    {
        self::assertStringNotContainsString('<iframe', $html, $path);
        // <script>, <img>, <source>, <video>, <audio>, <track> and the kinds of <link> that fetch something.
        preg_match_all('#<(?:script|img|source|video|audio|track|embed|object|input)\b[^>]*?\s(?:src|srcset|poster|data)="([^"]+)"#i', $html, $tags);
        preg_match_all('#<link\b(?=[^>]*\brel="[^"]*(?:stylesheet|icon|preload|preconnect|prefetch|manifest))[^>]*\bhref="([^"]+)"#i', $html, $links);
        foreach ([...$tags[1], ...$links[1]] as $address) {
            foreach (explode(',', html_entity_decode($address)) as $one) {
                $one = trim($one);
                $own = array_any(['https://demo.example', ...$allowed], static fn (string $origin): bool => str_starts_with($one, $origin . '/'));
                self::assertTrue($own || preg_match('#^(?:https?:|//)#i', $one) !== 1, $path . ' loads ' . $one);
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(array $input): void
    {
        $application = $this->kernel()->console();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run($input, ['interactive' => false, 'capture_stderr_separately' => true]), $tester->getErrorOutput());
    }

    private function kernel(): Kernel
    {
        return Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]);
    }
}
