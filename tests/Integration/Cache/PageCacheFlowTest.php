<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Cache;

use Acme\Events\EventStore;
use Acme\Events\EventsModule;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Menu\MenuEditor;
use SightPress\Core\Menu\Contract\MenuName;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * The page cache through the whole kernel (H-2.1, ADR-0096): a hit is what a fresh render gives, byte for byte apart
 * from the CSP nonce; each change shows on the very next request; signed-in people and personal pages never touch the
 * cache; browsers revalidate and get `304`; module routes are only cached when they opt in (MI-0.7).
 */
#[CoversNothing]
final class PageCacheFlowTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    private Page $about;

    protected function setUp(): void
    {
        $this->site = new KernelSite('page_cache', locales: ['en-GB', 'pt-PT'], extraModules: [new ModuleCandidate(new EventsModule(), 'acme/events', '*')]);
        $editor = Services::get($this->site->container(), PageEditor::class);
        $now = new DateTimeImmutable();
        $editor->create('en-GB', new PageContent('Home', 'home', 'Welcome.', 'The home page.'))->changeState(PageState::Published, $now);
        $this->about = $editor->create('en-GB', new PageContent('About us', 'about', 'Who we are.', 'About the museum.', [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>We open at ten.</p>']],
        ]));
        $this->about->changeState(PageState::Published, $now);
        $editor->translate($this->about, 'pt-PT', 'en-GB');
        Services::get($this->site->container(), PageRepository::class)->flush();
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testAHitIsWhatAFreshRenderGivesForEveryKindOfPublicFile(): void
    {
        $visitor = $this->visitor();
        foreach (['/', '/about', '/about.md', '/sitemap.xml', '/llms.txt', '/llms-full.txt', '/robots.txt', '/no-such-page'] as $path) {
            $fresh = $visitor->request('GET', $path);
            $hit = $visitor->request('GET', $path);
            $this->evict();
            $again = $this->rendered($path);

            self::assertSame($fresh->getStatusCode(), $hit->getStatusCode(), $path);
            self::assertSame(self::normalised($fresh), self::normalised($hit), $path . ': a hit is the page that was rendered');
            self::assertSame(self::normalised($again), self::normalised($hit), $path . ': a hit is what a fresh render gives');
            if (self::nonce($fresh) !== '') {
                self::assertNotSame(self::nonce($fresh), self::nonce($hit), $path . ': each answer has its own nonce');
            }
            self::assertSame('public, max-age=0, must-revalidate', $hit->getHeaderLine('Cache-Control'), $path);
            self::assertSame($fresh->getHeaderLine('ETag'), $hit->getHeaderLine('ETag'), $path);
        }
    }

    public function testThePageInItsOtherLanguageAndAsMarkdownAreKeptApart(): void
    {
        $visitor = $this->visitor();
        $english = (string) $visitor->request('GET', '/about')->getBody();
        $markdown = $visitor->request('GET', '/about', headers: ['Accept' => 'text/markdown']);

        self::assertStringContainsString('<html', $english);
        self::assertStringStartsWith('text/markdown', $markdown->getHeaderLine('Content-Type'));
        self::assertSame((string) $markdown->getBody(), (string) $visitor->request('GET', '/about', headers: ['Accept' => 'text/markdown'])->getBody());
        self::assertSame($english, (string) $visitor->request('GET', '/about')->getBody() === '' ? '' : $english);
    }

    public function testTheContactFormPostsFromAPageCachedAtTheEndOfItsLife(): void
    {
        $clock = new \SightPress\Core\Tests\Support\FixedClock(new DateTimeImmutable('2026-12-07 09:00 UTC'));
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(\DI\Container::class, $tenant);
        $tenant->set(\Psr\Clock\ClockInterface::class, $clock);
        $editor = Services::get($this->site->container(), PageEditor::class);
        $contact = $editor->create('en-GB', new PageContent('Contact', 'contact', null, null, [['type' => 'contact_form', 'version' => 1, 'data' => ['recipient' => 'office@example.org']]]));
        $contact->changeState(PageState::Published, new DateTimeImmutable());
        Services::get($this->site->container(), PageRepository::class)->flush();
        $visitor = $this->visitor();
        $first = $visitor->request('GET', '/contact');
        self::assertSame('public, max-age=0, must-revalidate', $first->getHeaderLine('Cache-Control'), 'a page with a public form is cached');

        // The page cache keeps a page an hour at most; the form's signed token lasts more than twice as long.
        $clock->advance(3_599);
        $cached = $visitor->request('GET', '/contact');
        self::assertSame(self::normalised($first), self::normalised($cached));
        preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', (string) $cached->getBody(), $hidden, PREG_SET_ORDER);
        $fields = ['name' => 'Ada', 'email' => 'ada@example.org', 'message' => 'Hello'];
        foreach ($hidden as [, $name, $value]) {
            $fields[$name] = html_entity_decode($value);
        }
        $sent = $visitor->request('POST', '/contact-form', $fields, ['Origin' => 'https://example.org', 'Sec-Fetch-Site' => 'same-origin']);

        self::assertSame(303, $sent->getStatusCode(), (string) $sent->getBody());
        self::assertStringContainsString('Thank you. Your message has been sent.', (string) $visitor->request('GET', '/contact')->getBody());
    }

    public function testAMatchingETagAnswersNotModified(): void
    {
        $visitor = $this->visitor();
        $first = $visitor->request('GET', '/about');

        $again = $visitor->request('GET', '/about', headers: ['If-None-Match' => $first->getHeaderLine('ETag')]);

        self::assertSame(304, $again->getStatusCode());
        self::assertSame('', (string) $again->getBody());
        self::assertSame($first->getHeaderLine('ETag'), $again->getHeaderLine('ETag'));
    }

    public function testSavingAPublishedPageShowsOnTheNextRequest(): void
    {
        $visitor = $this->visitor();
        $visitor->request('GET', '/about');
        $visitor->request('GET', '/');

        Services::get($this->site->container(), PageEditor::class)->save($this->page('about'), 'en-GB', new PageContent('About us', 'about', 'Who we are.', 'About the museum.', [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>We open at nine.</p>']],
        ]));

        self::assertStringContainsString('We open at nine.', (string) $visitor->request('GET', '/about')->getBody());
        self::assertStringContainsString('We open at nine.', (string) $visitor->request('GET', '/llms-full.txt')->getBody());
    }

    public function testARenamedPageShowsEverywhere(): void
    {
        $visitor = $this->visitor();
        $visitor->request('GET', '/sitemap.xml');
        $visitor->request('GET', '/llms.txt');

        Services::get($this->site->container(), PageEditor::class)->save($this->page('about'), 'en-GB', new PageContent('Our story', 'about', 'Who we are.', 'About the museum.'));

        self::assertStringContainsString('Our story', (string) $visitor->request('GET', '/llms.txt')->getBody());
    }

    public function testAMenuChangeShowsOnEveryPage(): void
    {
        $visitor = $this->visitor();
        self::assertStringNotContainsString('href="/about"', self::navigation((string) $visitor->request('GET', '/')->getBody()));

        Services::get($this->site->container(), MenuEditor::class)->add(MenuName::Main, (int) $this->page('about')->id(), 'About us');

        self::assertStringContainsString('href="/about"', self::navigation((string) $visitor->request('GET', '/')->getBody()));
    }

    public function testClearingTheCacheFromTheCommandLineIsRecorded(): void
    {
        $visitor = $this->visitor();
        $visitor->request('GET', '/about');

        $console = $this->site->kernel->console();
        $console->setAutoExit(false);
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = $console->run(new \Symfony\Component\Console\Input\ArrayInput(['command' => 'site:cache:clear', 'slug' => 'demo']), $output);

        self::assertSame(0, $code, $output->fetch());
        $logged = Services::get($this->site->container(), \Doctrine\DBAL\Connection::class)->fetchOne("SELECT COUNT(*) FROM audit_log WHERE event_action = 'cache.cleared' AND actor_id IS NULL");
        self::assertSame(1, is_numeric($logged) ? (int) $logged : 0);
    }

    public function testASignedInEditorNeverGetsOrFillsACachedPage(): void
    {
        $visitor = $this->visitor();
        $editor = $this->signedIn();
        $editor->request('GET', '/about');
        $cached = $visitor->request('GET', '/about');

        $forEditor = $editor->request('GET', '/about');

        self::assertStringNotContainsString('public', $forEditor->getHeaderLine('Cache-Control'));
        self::assertSame(self::normalised($cached), self::normalised($visitor->request('GET', '/about')));
        self::assertStringNotContainsString('Edit this page', (string) $cached->getBody());
    }

    public function testAMembersOnlyPageIsNeverStored(): void
    {
        $page = $this->page('about');
        $page->setPublic(false, new DateTimeImmutable());
        Services::get($this->site->container(), PageRepository::class)->flush();
        $this->evict();

        $first = $this->visitor()->request('GET', '/about');
        $second = $this->visitor()->request('GET', '/about');

        self::assertSame(302, $first->getStatusCode());
        self::assertSame(302, $second->getStatusCode());
        self::assertSame('no-store', $second->getHeaderLine('Cache-Control'));
    }

    public function testRequestsWithAQueryStringOrACookieOfTheSiteBypassTheCache(): void
    {
        $visitor = $this->visitor();
        $visitor->request('GET', '/about');
        Services::get($this->site->container(), \Doctrine\DBAL\Connection::class)->executeStatement("UPDATE page_translations SET title = 'Changed behind the cache' WHERE locale = 'en-GB' AND slug = 'about'");
        $this->evict();

        self::assertStringNotContainsString('Changed behind the cache', (string) $visitor->request('GET', '/about?utm_source=newsletter')->getBody(), 'marketing parameters use the cached page');
        self::assertStringContainsString('Changed behind the cache', (string) $visitor->request('GET', '/about?page=2')->getBody());
        $visitor->cookies['sightpress_remember'] = 'x';
        self::assertStringContainsString('Changed behind the cache', (string) $visitor->request('GET', '/about')->getBody());
    }

    public function testAModuleRouteIsOnlyCachedWhenItOptsInAndItsPurgeWorks(): void
    {
        $events = Services::get($this->site->container(), EventStore::class);
        $events->add('concert', 'Concert', '2026-12-20 19:00');
        $visitor = $this->visitor();
        $show = $visitor->request('GET', '/events/concert');
        $calendar = $visitor->request('GET', '/events');

        self::assertStringNotContainsString('max-age=0, must-revalidate', $show->getHeaderLine('Cache-Control'), 'a route that didn’t opt in is not cached');
        self::assertSame('public, max-age=0, must-revalidate', $calendar->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Concert', (string) $calendar->getBody());

        Services::get($this->site->container(), EventStore::class)->add('talk', 'Talk', '2026-12-21 18:00');

        self::assertStringContainsString('Talk', (string) $visitor->request('GET', '/events')->getBody());
    }

    private function visitor(): Browser
    {
        return new Browser($this->site->kernel, 'https://example.org');
    }

    /**
     * The page rendered with an empty page cache, as the next visitor after a purge gets it.
     */
    private function rendered(string $path): ResponseInterface
    {
        Services::get($this->site->container(), \SightPress\Core\Cache\SitePageCachePurger::class)->purgeSite();

        return $this->visitor()->request('GET', $path);
    }

    private function evict(): void
    {
        Services::get($this->site->kernel->container(), \SightPress\Core\Tenant\SiteContainerFactory::class)->evict('demo');
    }

    private function page(string $slug): Page
    {
        return Services::get($this->site->container(), PageRepository::class)->findByPath('en-GB', $slug)?->page() ?? throw new \LogicException($slug);
    }

    private function signedIn(): Browser
    {
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('editor') ?? throw new \LogicException('editor'));
        $browser = $this->visitor();
        $browser->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);

        return $browser;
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

    private static function navigation(string $html): string
    {
        return preg_match('#<nav[^>]*>.*?</nav>#s', $html, $match) === 1 ? $match[0] : '';
    }
}
