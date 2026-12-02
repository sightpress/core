<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Template;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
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
 * The format locale through the whole kernel (I-9, D54): public pages are formatted in their own language whoever
 * reads them, the admin in the region of the admin language the person gets, and machine dates stay ISO 8601.
 */
#[CoversNothing]
final class FormatLocaleFlowTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testAPublicPageIsTheSameForEveryReaderAndInItsOwnLanguage(): void
    {
        $this->site = new KernelSite('formats', locales: ['en-GB', 'de-CH']);
        $this->pages(['en-GB' => 'about', 'de-CH' => 'ueber']);
        $visitor = new Browser($this->site->kernel, 'https://example.org');
        $member = $this->signedIn('en-US', admin: false);

        $english = $this->updated((string) $visitor->request('GET', '/about')->getBody());
        self::assertMatchesRegularExpression('/^\d{1,2} [A-Z][a-z]+ \d{4}$/', $english);
        self::assertSame($english, $this->updated((string) $member->request('GET', '/about')->getBody()), 'a reader who chose American English gets the page’s format');
        self::assertMatchesRegularExpression('/^\d{1,2}\. [A-Z][a-zä]+ \d{4}$/', $this->updated((string) $visitor->request('GET', '/de-ch/ueber')->getBody()));
    }

    public function testOnASiteWithOneLanguageEveryoneGetsItsFormat(): void
    {
        $this->site = new KernelSite('formats', locales: ['de-CH']);
        $this->pages(['de-CH' => 'ueber']);
        $member = $this->signedIn('fr-CA', admin: false);

        self::assertMatchesRegularExpression('/^\d{1,2}\. [A-Z][a-zä]+ \d{4}$/', $this->updated((string) $member->request('GET', '/ueber')->getBody()));
    }

    public function testTheAdminFormatsDatesInTheAdminLanguageThePersonGets(): void
    {
        $this->site = new KernelSite('formats', tenant: ['admin' => ['default_locale' => 'en-GB', 'draft_languages' => true]]);
        $this->pages(['en-GB' => 'about']);

        self::assertMatchesRegularExpression('#<time datetime="[0-9T:Z-]+">\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}:\d{2}</time>#', (string) $this->signedIn('de-CH')->request('GET', '/admin')->getBody());
        self::assertMatchesRegularExpression('#<time datetime="[0-9T:Z-]+">[A-Z][a-z]{2} \d{1,2}, \d{4}, \d{1,2}:\d{2}:\d{2}\x{202F}[AP]M</time>#u', (string) $this->signedIn('en-US')->request('GET', '/admin')->getBody());
    }

    public function testARegionThatIsNotOfferedGetsTheAdminLanguagesFormat(): void
    {
        $this->site = new KernelSite('formats', tenant: ['admin' => ['default_locale' => 'en-GB', 'draft_languages' => false]]);
        $this->pages(['en-GB' => 'about']);

        // de-CH isn't offered until it is reviewed: the screen is in British English, and so are its dates.
        self::assertMatchesRegularExpression('#<time datetime="[0-9T:Z-]+">\d{1,2} [A-Z][a-z]{2} \d{4}, \d{2}:\d{2}:\d{2}</time>#', (string) $this->signedIn('de-CH')->request('GET', '/admin')->getBody());
    }

    public function testMachineDatesStayIso(): void
    {
        $this->site = new KernelSite('formats', locales: ['de-CH', 'en-US']);
        $this->pages(['de-CH' => 'ueber', 'en-US' => 'about']);
        $visitor = new Browser($this->site->kernel, 'https://example.org');

        self::assertMatchesRegularExpression('#<lastmod>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})</lastmod>#', (string) $visitor->request('GET', '/sitemap-de-CH.xml')->getBody() . (string) $visitor->request('GET', '/sitemap.xml')->getBody());
        $html = (string) $visitor->request('GET', '/en-us/about')->getBody();
        self::assertMatchesRegularExpression('#"dateModified":\s*"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}#', $html);
        self::assertMatchesRegularExpression('#<time datetime="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z">[A-Z][a-z]+ \d{1,2}, \d{4}</time>#', $html);
    }

    /**
     * A home page, then published pages, one per locale, at these slugs.
     *
     * @param array<string, string> $slugs
     */
    private function pages(array $slugs): void
    {
        $container = $this->site->container();
        $editor = Services::get($container, PageEditor::class);
        $now = new DateTimeImmutable();
        // The first page is the home page, at /.
        $editor->create((string) array_key_first($slugs), new PageContent('Home', 'home', 'Welcome.', 'The home page.'))->changeState(PageState::Published, $now);
        foreach ($slugs as $locale => $slug) {
            $page = $editor->create($locale, new PageContent(ucfirst($slug), $slug, 'Text.', 'A page.'));
            $page->changeState(PageState::Published, $now);
        }
        Services::get($container, PageRepository::class)->flush();
    }

    private function updated(string $html): string
    {
        self::assertSame(1, preg_match('#<p class="page-updated">[^<]*<time datetime="[^"]+">([^<]+)</time>#', $html, $match), $html);

        return $match[1];
    }

    private function signedIn(string $locale, bool $admin = true): Browser
    {
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $email = 'ada-' . strtolower($locale) . '@example.org';
        $user = new User($email, 'Ada', 'Lovelace', 'Europe/London', $now, locale: $locale);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        if ($admin) {
            $roles = Services::get($container, RoleRepository::class);
            $roles->assign((int) $user->id(), $roles->findRole('admin') ?? throw new \LogicException('admin'));
        }
        $browser = new Browser($this->site->kernel, 'https://example.org');
        $browser->submit('/login', ['email' => $email, 'password' => self::PASSWORD]);

        return $browser;
    }
}
