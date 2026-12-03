<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Page;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * The page screens through the whole kernel (C-7.2): a contributor starts a page, builds it from blocks with the
 * editor's buttons, saves it and sends it for review; an editor approves and publishes it; visitors then see it.
 */
#[CoversNothing]
final class PageEditingFlowTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('page-editing');
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        foreach (['bea@example.org' => ['Bea', 'editor'], 'cleo@example.org' => ['Cleo', 'contributor']] as $email => [$name, $role]) {
            $user = new User($email, $name, 'Tester', 'Europe/London', $now);
            $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
            Services::get($container, UserRepository::class)->save($user);
            $roles = Services::get($container, RoleRepository::class);
            $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));
        }
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testAContributorWritesAPageAndAnEditorPublishesIt(): void
    {
        $cleo = $this->signedIn('cleo@example.org');
        self::assertStringContainsString('<a href="/admin/pages">Pages</a>', (string) $cleo->request('GET', '/admin')->getBody());
        $started = $cleo->submit('/admin/pages/new', ['title' => 'Opening hours', 'parent' => 'top', 'layout' => 'default']);
        self::assertSame(303, $started->getStatusCode());
        $edit = $started->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^/admin/pages/\d+$#', $edit);

        $fields = ['title' => 'Opening hours', 'slug' => 'hours', 'layout' => 'default', 'visibility' => 'public', 'summary' => 'When the library is open.', 'description' => 'Opening times of the library.'];
        $added = $cleo->submit($edit, $fields + ['op' => 'add:/blocks', 'add_type' => ['/blocks' => 'heading']]);
        self::assertSame(200, $added->getStatusCode());
        self::assertStringContainsString('Added a Heading block. It is block 1 of 1.', (string) $added->getBody());

        $blocks = [
            ['type' => 'heading', 'version' => '1', 'data' => ['text' => 'Every day', 'level' => '2'], 'styles' => ['align' => 'center', 'spacing' => 'medium']],
            ['type' => 'rich_text', 'version' => '1', 'data' => ['html' => '<p>From <strong>9</strong> to 5.</p><script>alert(1)</script>'], 'styles' => ['background' => 'muted', 'align' => 'start']],
        ];
        $saved = $cleo->submit($edit, $fields + ['op' => 'save', 'blocks' => $blocks]);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getBody());
        $editor = (string) $cleo->request('GET', $edit)->getBody();
        self::assertStringContainsString('Saved “Opening hours”.', $editor);
        self::assertStringContainsString('<legend>Look of block 1, Heading</legend>', $editor);
        self::assertMatchesRegularExpression('#<select id="en-gb-blocks-0-styles-align" name="blocks\[0\]\[styles\]\[align\]"[^>]*>.*?<option value="center" selected>Centre</option>#s', $editor);
        $stored = Services::get($this->site->container(), PageRepository::class)->find((int) substr($edit, strlen('/admin/pages/')));
        self::assertSame([['align' => 'center'], ['background' => 'muted']], array_map(static fn (array $block): mixed => $block['styles'] ?? null, $stored?->translation('en-GB')?->content()->blocks ?? []));

        $submitted = $cleo->submit($edit, ['transition' => 'submit', 'comment' => 'Ready'], $edit . '/workflow');
        self::assertSame(303, $submitted->getStatusCode());
        self::assertStringContainsString('You can’t change this page now: it is waiting for review.', (string) $cleo->request('GET', $edit)->getBody());

        $bea = $this->signedIn('bea@example.org');
        self::assertStringContainsString('Waiting for review', (string) $bea->request('GET', '/admin/pages?state=in_review')->getBody());
        self::assertSame(303, $bea->submit($edit, ['transition' => 'approve'], $edit . '/workflow')->getStatusCode());
        self::assertSame(303, $bea->submit($edit, ['transition' => 'publish'], $edit . '/workflow')->getStatusCode());
        $page = Services::get($this->site->container(), PageRepository::class)->find((int) substr($edit, strlen('/admin/pages/')));
        self::assertSame(PageState::Published, $page?->state());

        $visitor = new Browser($this->site->kernel, 'https://example.org');
        // The site's only page is its home page.
        self::assertSame('https://example.org/', $visitor->request('GET', '/hours')->getHeaderLine('Location'));
        $public = (string) $visitor->request('GET', '/')->getBody();
        self::assertStringContainsString('<div class="block-styled has-text-align-center"><h2 class="block-heading">Every day</h2></div>', $public);
        self::assertStringContainsString('<div class="block-styled block--background-muted"><div class="block-rich-text"><p>From <strong>9</strong> to 5.</p>', $public);
        self::assertStringContainsString(':where(.block--background-muted)', (string) $visitor->request('GET', '/assets/tokens.css')->getBody());
        self::assertStringNotContainsString('<script>alert', $public);
    }

    public function testAFormCutOffByTheServerNeverOverwritesThePage(): void
    {
        $bea = $this->signedIn('bea@example.org');
        $edit = $bea->submit('/admin/pages/new', ['title' => 'Opening hours', 'parent' => 'top', 'layout' => 'default'])->getHeaderLine('Location');
        $fields = ['title' => 'Opening hours', 'slug' => 'hours', 'layout' => 'default', 'visibility' => 'public', 'summary' => '', 'description' => ''];
        $blocks = [['type' => 'rich_text', 'version' => '1', 'data' => ['html' => '<p>From 9 to 5.</p>']]];
        self::assertSame(303, $bea->submit($edit, $fields + ['op' => 'save', 'blocks' => $blocks])->getStatusCode());
        $pages = Services::get($this->site->container(), PageRepository::class);
        $id = (int) substr($edit, strlen('/admin/pages/'));
        $before = $pages->find($id)?->translation('en-GB')?->content();
        $revisions = count($pages->revisions($pages->find($id) ?? throw new \LogicException('No page')));

        // PHP keeps the first max_input_vars fields and drops the rest: the last field, and some blocks, are missing.
        $page = (string) $bea->request('GET', $edit)->getBody();
        self::assertStringContainsString('<input type="hidden" name="form_end" value="1">', $page);
        preg_match_all('/<input type="hidden" name="(csrf_[a-z]+)" value="([^"]+)">/', $page, $csrf, PREG_SET_ORDER);
        $cut = $fields + ['op' => 'save', 'title' => 'Hours', 'blocks' => []];
        foreach (array_slice($csrf, 0, 2) as [, $name, $value]) {
            $cut[$name] = html_entity_decode($value);
        }
        $refused = $bea->request('POST', $edit, $cut);

        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Nothing was saved: the server received only part of the page', (string) $refused->getBody());
        self::assertCount($revisions, $pages->revisions($pages->find($id) ?? throw new \LogicException('No page')));
        $after = $pages->find($id)?->translation('en-GB')?->content();
        self::assertSame([$before?->title, $before?->blocks], [$after?->title, $after?->blocks]);
        self::assertSame('Opening hours', $after?->title);
        self::assertSame('<p>From 9 to 5.</p>', $after?->blocks[0]['data']['html'] ?? null);
    }

    private function signedIn(string $email): Browser
    {
        $browser = new Browser($this->site->kernel, 'https://example.org');
        $browser->submit('/login', ['email' => $email, 'password' => self::PASSWORD]);

        return $browser;
    }
}
