<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Site;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Menu\MenuEditor;
use SightPress\Core\Menu\Contract\MenuName;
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
 * A site with one language shows nothing about languages (I-10, D55), even with translations stored from when it
 * had two: every public page type and admin screen is swept for a switcher, `hreflang`, translation screens and
 * language columns. Adding the language back shows them again with the stored translation; removing it again keeps
 * the translation in the database.
 */
#[CoversNothing]
final class SingleLanguageSiteTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    /** Public addresses, and what they are: an HTML page unless the type says otherwise. */
    private const array PUBLIC = [
        '/' => 'html', '/about' => 'html', '/about.md' => 'markdown', '/search?q=story' => 'html',
        '/sitemap.xml' => 'xml', '/llms.txt' => 'text', '/llms-full.txt' => 'text',
    ];

    /** Markup that is only there for a site with more than one language. */
    private const array LANGUAGE_UI = [
        'hreflang', 'language-switcher', 'og:locale:alternate', 'xhtml:link', '## Pages in', 'translations-title',
        'Translate into', 'Draft a translation into', 'Start the European Portuguese translation', 'European Portuguese',
        '<th scope="col">Language</th>', 'Text in British English', 'Alt text in', 'Captions file in', 'pt-pt/',
    ];

    private KernelSite $site;

    private int $about;

    private int $entry;

    protected function setUp(): void
    {
        $this->site = new KernelSite('single', locales: ['en-GB', 'pt-PT']);
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $editor = Services::get($container, PageEditor::class);
        $home = $editor->create('en-GB', new PageContent('Welcome', 'welcome', 'Hello.', 'The home page.'));
        $about = $editor->create('en-GB', new PageContent('About us', 'about', 'Our story.', 'All about us.', [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Our story', 'level' => 2]],
        ]));
        $home->changeState(PageState::Published, $now);
        $about->changeState(PageState::Published, $now);
        foreach ([[$home, 'Bem-vindo'], [$about, 'Sobre nós']] as [$page, $title]) {
            $editor->save($page, 'pt-PT', new PageContent($title, null, 'A nossa história.'));
            $editor->publishTranslation($page, 'pt-PT', true);
        }
        Services::get($container, PageRepository::class)->flush();
        $this->about = (int) $about->id();
        $this->entry = (int) Services::get($container, MenuEditor::class)->add(MenuName::Main, $this->about)->id();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('admin') ?? throw new \LogicException('admin'));
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testNothingAboutLanguagesWithOneAndEverythingBackWithTwo(): void
    {
        $ada = new Browser($this->site->kernel, 'https://example.org');
        $ada->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);
        $visitor = new Browser($this->site->kernel, 'https://example.org');
        self::assertStringContainsString('hreflang="pt-PT"', (string) $visitor->request('GET', '/about')->getBody(), 'two languages to start with');

        self::assertSame(303, $ada->submit('/admin/settings/languages/remove?locale=pt-PT', ['locale' => 'pt-PT'], '/admin/settings/languages/remove')->getStatusCode());

        foreach (self::PUBLIC as $path => $type) {
            $response = $visitor->request('GET', $path, ['Accept-Language' => 'pt-PT,pt;q=0.9']);
            self::assertSame(200, $response->getStatusCode(), $path);
            $this->assertNoLanguages($response, $path);
            self::assertStringNotContainsString('Accept-Language', $response->getHeaderLine('Vary'), $path);
        }
        self::assertSame(404, $visitor->request('GET', '/sitemap-en-GB.xml')->getStatusCode(), 'one sitemap, no sitemap per language');
        foreach ($this->screens() as $path) {
            $response = $ada->request('GET', $path);
            self::assertSame(200, $response->getStatusCode(), $path);
            $this->assertNoLanguages($response, $path, admin: true);
        }
        self::assertSame(404, $ada->request('GET', '/admin/pages/' . $this->about . '?locale=pt-PT')->getStatusCode(), 'its translation can’t be edited');
        self::assertSame(301, $visitor->request('GET', '/pt-pt/sobre-nos')->getStatusCode(), 'its address leads to the page');

        $ada->submit('/admin/settings/languages', ['locale' => 'pt-PT']);
        self::assertStringContainsString('hreflang="pt-PT"', (string) $visitor->request('GET', '/about')->getBody());
        self::assertStringContainsString('language-switcher', (string) $visitor->request('GET', '/about')->getBody());
        self::assertStringContainsString('Accept-Language', $visitor->request('GET', '/')->getHeaderLine('Vary'));
        self::assertSame(200, $visitor->request('GET', '/pt-pt/sobre-nos')->getStatusCode(), 'the stored translation is back');
        $editor = (string) $ada->request('GET', '/admin/pages/' . $this->about)->getBody();
        self::assertStringContainsString('id="translations-title"', $editor);
        self::assertStringContainsString('Text in European Portuguese', (string) $ada->request('GET', '/admin/menus/' . $this->entry)->getBody());

        $ada->submit('/admin/settings/languages/remove?locale=pt-PT', ['locale' => 'pt-PT'], '/admin/settings/languages/remove');
        $stored = Services::get($this->site->container(), PageRepository::class)->find($this->about)?->translation('pt-PT');
        self::assertSame('Sobre nós', $stored?->title(), 'removing a language never deletes what was written in it');
    }

    /**
     * Every admin screen that could show something about languages. The audit log isn't one: it is the record of
     * what happened, translations included.
     *
     * @return list<string>
     */
    private function screens(): array
    {
        $page = '/admin/pages/' . $this->about;

        return [
            '/admin', '/admin/pages', $page, $page . '/revisions', $page . '/revisions/1', '/admin/redirects',
            '/admin/menus', '/admin/menus/' . $this->entry, '/admin/media', '/admin/settings',
            '/admin/users', '/account',
        ];
    }

    private function assertNoLanguages(ResponseInterface $response, string $path, bool $admin = false): void
    {
        $body = (string) $response->getBody();
        if ($admin) {
            // The admin panel's own language list is about the admin's languages, not the site's; the message after
            // removing the language says which one it was.
            $body = (string) preg_replace(['#<form action="/account/language".*?</form>#s', '#<div class="messages" role="status">.*?</div>#s'], '', $body);
        }
        foreach (self::LANGUAGE_UI as $marker) {
            self::assertStringNotContainsString($marker, $body, $path);
        }
        self::assertStringNotContainsString('hreflang', $response->getHeaderLine('Link'), $path);
    }
}
