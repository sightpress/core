<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Security;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Block\Contract\BlockValidator;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Entity\Media;
use SightPress\Core\Media\MediaFormat;
use SightPress\Core\Media\MediaRepository;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageException;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Page\Provisioning\DemoPages;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleName;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Search\SearchIndex;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Canary;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * H-1.5: the canary in everything an editor or admin writes that visitors and other editors read — every text field
 * of every core block type (one field at a time, whatever the block checks let through), placeholder values and
 * fallbacks, a member's name, the site's name and profile, a page's title, summary and search title, and media
 * texts. Each payload is refused or shows up escaped in every output: the public page and its JSON-LD, the Markdown
 * alternate of the blocks, search results, the sitemap, the block editor and the three document editors.
 */
#[CoversNothing]
final class HostileContentTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private static ?KernelSite $site = null;

    /** @var array<string, int> */
    private static array $media = [];

    private static int $members = 0;

    public static function setUpBeforeClass(): void
    {
        self::$site = new KernelSite('hostile_content');
        $container = self::$site->container();
        $now = new DateTimeImmutable();
        $files = [
            'picture' => [new MediaFormat('image/jpeg', MediaKind::Image, 'jpg', 'JPEG'), 800, 600],
            'video' => [new MediaFormat('video/mp4', MediaKind::Video, 'mp4', 'MP4 video'), null, null],
            'audio' => [new MediaFormat('audio/mpeg', MediaKind::Audio, 'mp3', 'MP3 audio'), null, null],
            'document' => [new MediaFormat('application/pdf', MediaKind::Document, 'pdf', 'PDF'), null, null],
            'captions' => [new MediaFormat('text/vtt', MediaKind::Document, 'vtt', 'WebVTT captions'), null, null],
        ];
        $repository = Services::get($container, MediaRepository::class);
        foreach ($files as $name => [$format, $width, $height]) {
            $media = new Media(bin2hex(random_bytes(16)), hash('sha256', $name), $format, $name . '.' . $format->extension, $name . '.' . $format->extension, 100, $width, $height, [], null, $now);
            $media->publish($now);
            $repository->save($media);
            self::$media[$name] = (int) $media->id();
        }
        self::user('admin@example.org', 'Ada', RoleName::ADMIN);
        $editor = Services::get($container, PageEditor::class);
        $editor->create('en-GB', new PageContent('Home', 'home'))->changeState(PageState::Published, $now);
        Services::get($container, PageRepository::class)->flush();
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
    public function testEveryTextAnEditorWritesIsEscapedOrRefusedEverywhere(string $value): void
    {
        $container = self::container();
        $now = new DateTimeImmutable();
        $short = mb_substr($value, 0, 150);
        if (array_key_exists($value, array_flip(Canary::payloads()))) {
            $settings = Services::get($container, SiteSettings::class);
            foreach ([SiteProfile::NAME, SiteProfile::DESCRIPTION, SiteProfile::LEGAL_NAME, SiteProfile::ADDRESS, SiteProfile::EMAIL, SiteProfile::PHONE] as $key) {
                $settings->set($key, $short);
            }
        }
        $member = self::user(sprintf('member%d@example.org', ++self::$members), mb_substr($short, 0, 100), RoleName::MEMBER);

        $blocks = $this->acceptedBlocks($value);
        $placeholders = $this->accepted(self::placeholders($short));
        self::assertCount(count(self::placeholders('Ada')), $this->accepted(self::placeholders('Ada')), 'every block with details is a block the checks accept');
        $blocks = [...$blocks, ...$placeholders];

        $editor = Services::get($container, PageEditor::class);
        $page = $this->page($editor, 'fuzz', $value, $blocks, $now);
        $members = $this->page($editor, 'members', $value, $placeholders, $now);
        // The page's own title and summary stay plain here: this page is read for what its blocks say in Markdown.
        $this->page($editor, 'fuzz-blocks', '', $blocks, $now);
        $members->setPublic(false, $now);
        Services::get($container, PageRepository::class)->flush();
        Services::get($container, SearchIndex::class)->reindex();

        // A new address for each case, so the search's rate limit doesn't refuse the later cases.
        $visitor = new Browser(self::site()->kernel, 'https://example.org', '198.18.1.' . self::$members);
        foreach (['/fuzz', '/', '/search?q=' . Canary::MARK, '/search?q=hello'] as $path) {
            $this->assertSafePage($visitor->request('GET', $path), $path);
        }
        $markdown = $visitor->request('GET', '/fuzz-blocks.md');
        self::assertSame(200, $markdown->getStatusCode());
        Canary::assertSafeHeaders($markdown);
        Canary::assertSafeMarkdown((string) $markdown->getBody(), '/fuzz-blocks.md');
        foreach (['/fuzz.md', '/llms.txt'] as $path) {
            $text = $visitor->request('GET', $path);
            self::assertSame(200, $text->getStatusCode(), $path);
            Canary::assertSafeHeaders($text);
        }
        $sitemap = (string) $visitor->request('GET', '/sitemap.xml')->getBody();
        self::assertNotFalse(simplexml_load_string($sitemap), 'the sitemap is still XML');
        self::assertStringNotContainsString('<' . Canary::MARK, $sitemap);

        $reader = new Browser(self::site()->kernel, 'https://example.org', '198.51.100.' . self::$members);
        self::assertSame(303, $reader->submit('/login', ['email' => $member->email(), 'password' => self::PASSWORD])->getStatusCode());
        $this->assertSafePage($reader->request('GET', '/members'), '/members, signed in');

        $admin = new Browser(self::site()->kernel, 'https://example.org', '203.0.113.' . self::$members);
        self::assertSame(303, $admin->submit('/login', ['email' => 'admin@example.org', 'password' => self::PASSWORD])->getStatusCode());
        $edit = '/admin/pages/' . $page->id();
        foreach ([$edit, $edit . '/as/html', $edit . '/as/markdown', $edit . '/as/text', $edit . '/revisions', '/admin/pages', '/admin/settings', '/admin'] as $path) {
            $this->assertSafePage($admin->request('GET', $path), $path);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function postedBlocks(): iterable
    {
        $deep = 'x';
        for ($level = 0; $level < 60; ++$level) {
            $deep = ['type' => 'columns', 'version' => '1', 'data' => ['columns' => [['blocks' => [$deep]]]]];
        }
        yield 'unknown keys' => [[['type' => 'heading', 'version' => '1', 'data' => ['text' => 'Hi', 'level' => '2', 'onclick' => 'spcanary()', '__proto__' => ['x' => 1]], 'styles' => ['spcanary' => 'x', 'align' => '" onfocus="spcanary()'], 'extra' => 'spcanary']]];
        yield 'wrong types' => [[['type' => ['heading'], 'version' => ['x'], 'data' => 'spcanary'], ['type' => 'heading', 'version' => '-5', 'data' => ['text' => ['spcanary'], 'level' => ['2']]], ['type' => 'image', 'version' => '1', 'data' => ['media' => 'spcanary', 'alt' => ['x']]], 'spcanary', 42]];
        yield 'an unknown type with kept data' => [[['type' => 'spcanary.block', 'version' => '1', 'kept' => json_encode(['html' => '<script>spcanary()</script>'])]]];
        yield 'a locked block forged as kept data' => [[['type' => 'gone.type', 'version' => '1', 'kept' => str_repeat('[', 100_000)]]];
        yield 'deep nesting' => [[$deep]];
        yield 'very long strings' => [[['type' => 'heading', 'version' => '1', 'data' => ['text' => str_repeat('spcanary ', 200_000), 'level' => '2']], ['type' => 'rich_text', 'version' => '1', 'data' => ['html' => str_repeat('<p>spcanary</p>', 200_000)]]]];
        yield 'too many blocks' => [array_fill(0, PageContent::MAX_BLOCKS + 5, ['type' => 'heading', 'version' => '1', 'data' => ['text' => 'spcanary', 'level' => '2']])];
        // Over the table's caps, but within the fields PHP takes from one form (max_input_vars, 5,000 recommended).
        yield 'a table over its caps' => [[['type' => 'table', 'version' => '1', 'data' => ['caption' => 'Big', 'columns' => array_fill(0, 20, ['heading' => 'h']), 'rows' => array_fill(0, 200, ['cells' => array_fill(0, 20, ['html' => 'c'])])]]]];
    }

    /**
     * Block data as the block editor's form posts it, but shaped by hand: refused or cleaned, never a 500, never
     * stored over its caps, and the editor shows it escaped.
     */
    #[DataProvider('postedBlocks')]
    public function testBlockDataFromTheEditorIsCheckedWhateverItsShape(mixed $blocks): void
    {
        $container = self::container();
        $page = Services::get($container, PageEditor::class)->create('en-GB', new PageContent('Posted ' . ++self::$members));
        Services::get($container, PageRepository::class)->flush();
        $admin = new Browser(self::site()->kernel, 'https://example.org', '203.0.113.' . (100 + self::$members));
        self::assertSame(303, $admin->submit('/login', ['email' => 'admin@example.org', 'password' => self::PASSWORD])->getStatusCode());
        $edit = '/admin/pages/' . $page->id();

        $response = $admin->submit($edit, ['title' => 'Posted', 'slug' => 'posted-' . self::$members, 'layout' => 'default', 'visibility' => 'public', 'summary' => '', 'description' => '', 'op' => 'save', 'blocks' => $blocks]);

        self::assertContains($response->getStatusCode(), [303, 422], (string) $response->getStatusCode());
        Canary::assertSafeHtml((string) $response->getBody(), 'the answer to the save');
        $this->assertSafePage($admin->request('GET', $edit), $edit);
        $json = Services::get($container, \Doctrine\DBAL\Connection::class)->createQueryBuilder()->select('blocks')->from('page_translations')->where('page_id = :id')->setParameter('id', $page->id())->executeQuery()->fetchOne();
        $json = is_string($json) ? $json : '[]';
        $stored = json_decode($json, true);
        self::assertIsArray($stored);
        self::assertLessThanOrEqual(PageContent::MAX_BLOCKS, count($stored));
        self::assertStringNotContainsString('spcanary.block', $json, 'an unknown type is never stored');
        self::assertStringNotContainsString('onclick', $json, 'an unknown field is never stored');
        self::assertLessThan(1_000_000, strlen($json), 'nothing over its cap is stored');
    }

    /**
     * Blocks whose texts and links hold details (placeholders) and fallbacks: the reader's names (the value, on the
     * members-only page), the site's profile (the value too), and the value as a fallback, as far as a fallback may
     * hold it. Each detail is filled in as text, as escaped text in rich text, or percent-encoded in a link.
     *
     * @return list<array<string, mixed>>
     */
    private static function placeholders(string $value): array
    {
        $fallback = mb_substr(trim((string) preg_replace('/["<>{}\r\n]+/', ' ', mb_scrub($value))), 0, 100);
        $fallback = $fallback === '' ? 'friend' : $fallback;
        $text = '{{ user.first_name | "' . $fallback . '" }} {{ user.display_name }} {{ site.legal_name }} {{ site.address }}';
        // A button's text is at most 80 characters, details included.
        $label = '{{ user.display_name }} {{ site.legal_name }}';
        $short = mb_substr($fallback, 0, 40);

        return [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Hello {{ user.first_name | "' . $value . '" }}, from {{ site.name }} on {{ page.title }}.</p><p>' . $value . '</p>']],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p><a href="/greet/{{ user.first_name }}">' . $text . '</a> <a href="mailto:{{ site.email }}">{{ site.email }}</a> <a href="tel:{{ site.phone }}">{{ site.phone }}</a> <a href="https://example.org/?n={{ user.display_name | &quot;' . htmlspecialchars($fallback) . '&quot; }}">n</a></p>']],
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => $text, 'level' => 2]],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => $label, 'url' => '/greet/{{ user.first_name | "' . $fallback . '" }}', 'style' => 'primary']],
            ['type' => 'button_group', 'version' => 1, 'data' => ['buttons' => [
                ['text' => $label, 'url' => 'mailto:{{ site.email }}', 'style' => 'primary'],
                ['text' => '{{ site.phone }}', 'url' => 'tel:{{ site.phone }}', 'style' => 'secondary'],
                ['text' => '{{ user.display_name | "' . $short . '" }}', 'url' => '{{ site.url }}/greet/{{ user.display_name }}', 'style' => 'secondary'],
            ]]],
        ];
    }

    /**
     * The demo page's blocks with the value in one text field at a time, as the block checks clean them; blocks the
     * checks refuse are left out (refusing is a safe answer).
     *
     * @return list<array<string, mixed>>
     */
    private function acceptedBlocks(string $value): array
    {
        $demo = DemoPages::everyBlock(static fn (string $name): int => self::$media[$name], 'office@example.org');
        $mutated = [];
        foreach ($demo as $block) {
            foreach (self::leaves($block['data']) as $path) {
                $mutated[] = ['data' => self::with($block['data'], $path, $value)] + $block;
            }
        }

        return $this->accepted($mutated);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private function accepted(array $blocks): array
    {
        $validator = Services::get(self::container(), BlockValidator::class);
        $accepted = [];
        foreach ($blocks as $block) {
            try {
                // Checked twice, as saving a page checks its blocks again: rich text the checks empty is refused then.
                $accepted = [...$accepted, ...$validator->validate($validator->validate([$block])->blocks)->blocks];
            } catch (InvalidBlocks) {
                continue;
            }
        }

        return array_slice($accepted, 0, PageContent::MAX_BLOCKS);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function page(PageEditor $editor, string $slug, string $value, array $blocks, DateTimeImmutable $now): Page
    {
        $pages = Services::get(self::container(), PageRepository::class);
        $existing = null;
        foreach ($pages->all() as $page) {
            if ($page->translation('en-GB')?->slug() === $slug) {
                $existing = $page;
            }
        }
        $content = static function (string $title, ?string $summary) use ($slug, $blocks, $value): PageContent {
            return new PageContent($title, $slug, $summary, $summary, $blocks, seoTitle: $summary === null ? null : mb_substr($value, 0, PageContent::SEO_TITLE_MAX_LENGTH));
        };
        try {
            $made = $value === '' ? $content('Fuzz ' . $slug, null) : $content(mb_substr($value, 0, PageContent::TITLE_MAX_LENGTH), mb_substr($value, 0, PageContent::SUMMARY_MAX_LENGTH));
        } catch (PageException) {
            $made = $content('Fuzz ' . $slug, null);
        }
        if ($existing === null) {
            $existing = $editor->create('en-GB', $made);
            $existing->changeState(PageState::Published, $now);
        } else {
            $editor->save($existing, 'en-GB', $made);
        }
        $pages->flush();

        return $existing;
    }

    private function assertSafePage(ResponseInterface $response, string $path): void
    {
        self::assertContains($response->getStatusCode(), [200, 404], $path);
        Canary::assertSafeHeaders($response);
        Canary::assertSafeHtml((string) $response->getBody(), $path);
    }

    /**
     * The paths of every text in block data, nested blocks' too (never their type).
     *
     * @param array<array-key, mixed> $data
     * @param list<array-key>         $at
     *
     * @return list<list<array-key>>
     */
    private static function leaves(array $data, array $at = []): array
    {
        $paths = [];
        foreach ($data as $key => $value) {
            if (is_string($value) && $key !== 'type') {
                $paths[] = [...$at, $key];
            } elseif (is_array($value)) {
                $paths = [...$paths, ...self::leaves($value, [...$at, $key])];
            }
        }

        return $paths;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<array-key>         $path
     *
     * @return array<array-key, mixed>
     */
    private static function with(array $data, array $path, string $value): array
    {
        $key = array_shift($path) ?? throw new \LogicException('An empty path');
        $data[$key] = $path === [] ? $value : self::with(is_array($data[$key] ?? null) ? $data[$key] : [], $path, $value);

        return $data;
    }

    private static function user(string $email, string $firstName, string $role): User
    {
        $container = self::container();
        $now = new DateTimeImmutable();
        $user = new User($email, $firstName === '' ? 'Member' : $firstName, 'Tester', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));

        return $user;
    }

    private static function site(): KernelSite
    {
        return self::$site ?? throw new \LogicException('No site');
    }

    private static function container(): ContainerInterface
    {
        return self::site()->container();
    }
}
