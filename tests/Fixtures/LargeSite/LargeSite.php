<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Fixtures\LargeSite;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\Slug;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Search\SearchIndex;
use SightPress\Core\Site\Contract\FirstAdmin;
use SightPress\Core\Site\Contract\SiteProvisioning;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\ManyBlocks;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * A large site for performance work (H-2.0), test-only: never a command shipped to operators.
 *
 * It starts like `site:create --with-demo-content` in British English and European Portuguese (so it has the page
 * with every kind of block, the starter pages, the demo media, accounts and menus), then adds pages, media and people
 * straight through DBAL in multi-row inserts, so it builds in minutes on every engine of the DB matrix:
 *
 * - 20 sections at the top; the first, *Events* (`/events`), lists its 500 pages with a `page_list` block;
 * - the other pages under the other 19 sections, a fifth of them one level down and the rest two levels down, each
 *   written and published in both languages with a rotation of block kinds (text, pictures, lists, quotes, tables,
 *   callouts, questions, a hero, a gallery, an accordion, code and columns); one in fifty is for members only and
 *   one in fifty is a draft;
 * - media items (pictures) and people (one admin who can sign in, the rest editors, contributors and members);
 * - six sections in the main menu with five pages under each, and six more in the footer;
 * - the site search index, rebuilt.
 *
 * The same arguments always build the same site.
 */
final class LargeSite
{
    public const string ADMIN_EMAIL = 'ada@example.org';

    public const string PASSWORD = 'Correct horse battery staple 7!';

    private const array SECTIONS = [
        ['Events', 'Eventos'], ['News', 'Notícias'], ['Visit us', 'Visite-nos'], ['Collections', 'Coleções'],
        ['Learning', 'Aprendizagem'], ['Research', 'Investigação'], ['Families', 'Famílias'], ['Schools', 'Escolas'],
        ['Volunteering', 'Voluntariado'], ['Membership', 'Sócios'], ['Exhibitions', 'Exposições'], ['Archive', 'Arquivo'],
        ['Community', 'Comunidade'], ['Projects', 'Projetos'], ['Support us', 'Apoie-nos'], ['Shop', 'Loja'],
        ['Venue hire', 'Aluguer de espaços'], ['Access guides', 'Guias de acesso'], ['Press', 'Imprensa'], ['Jobs', 'Emprego'],
    ];

    private const array LOCALES = ['en-GB', 'pt-PT'];

    private const array FIRST_NAMES = ['Ada', 'Bea', 'Cleo', 'Dev', 'Ema', 'Femi', 'Gil', 'Hana', 'Ivo', 'Jo', 'Kai', 'Lia', 'Mo', 'Nia', 'Oto', 'Pia'];

    private const array LAST_NAMES = ['Okafor', 'Martins', 'Silva', 'Nowak', 'Khan', 'Murphy', 'Costa', 'Ferreira', 'Jones', 'Yusuf', 'Santos', 'Evans'];

    /** @var array<string, float> seconds each step took */
    public array $timings = [];

    public int $everyBlockId = 0;

    public int $adminId = 0;

    private readonly FixtureText $text;

    private readonly Connection $connection;

    private readonly string $now;

    /** @var list<int> */
    private array $mediaIds = [];

    /** @var list<int> the sections' page ids */
    private array $sectionIds = [];

    /** @var array<int, list<int>> section index → the first page ids under it, for the menus */
    private array $menuPages = [];

    private function __construct(public readonly KernelSite $site)
    {
        $this->text = new FixtureText();
        $this->connection = Services::get($site->container(), Connection::class);
        $this->now = '2026-12-01 09:00:00';
    }

    /**
     * Builds the site. With fewer pages (for the integration suite) it has the same shape, smaller.
     */
    public static function build(string $name, int $pages = 10_000, int $media = 1_000, int $people = 500): self
    {
        $start = hrtime(true);
        $fixture = new self(new KernelSite($name, environment: 'production', locales: self::LOCALES));
        $fixture->timings['site'] = self::since($start);
        $fixture->step('demo content', $fixture->demo(...));
        $fixture->step('people', static fn () => $fixture->people($people));
        $fixture->step('media', static fn () => $fixture->media($media));
        $fixture->step('pages', static fn () => $fixture->pages($pages));
        $fixture->step('menus', $fixture->menus(...));
        $fixture->step('search index', $fixture->reindex(...));
        // The pages were written behind the ORM's back: the next request starts with a fresh container.
        Services::get($fixture->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
        $fixture->timings['total'] = self::since($start);

        return $fixture;
    }

    /**
     * How many rows a table has.
     */
    public function count(string $table): int
    {
        return $this->number('SELECT COUNT(*) FROM ' . $table);
    }

    /**
     * A browser signed in as the fixture's admin.
     */
    public function signIn(): Browser
    {
        $browser = new Browser($this->site->kernel, 'https://example.org');
        $browser->submit('/login', ['email' => self::ADMIN_EMAIL, 'password' => self::PASSWORD]);
        if ($browser->request('GET', '/admin')->getStatusCode() !== 200) {
            throw new LogicException('The fixture\'s admin could not sign in.');
        }

        return $browser;
    }

    /**
     * The database engine the site runs on (`sqlite`, `mysql`, `mariadb`, `postgres`), for the benchmark's results.
     */
    public function engine(): string
    {
        $platform = $this->connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform => 'sqlite',
            $platform instanceof \Doctrine\DBAL\Platforms\MariaDBPlatform => 'mariadb',
            $platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform => 'mysql',
            $platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform => 'postgres',
            default => $platform::class,
        };
    }

    public function remove(): void
    {
        $this->site->remove();
    }

    private function step(string $name, \Closure $step): void
    {
        $start = hrtime(true);
        $step();
        $this->timings[$name] = self::since($start);
    }

    private static function since(int|float $start): float
    {
        return (hrtime(true) - $start) / 1e9;
    }

    private function demo(): void
    {
        $container = $this->site->container();
        $event = new SiteProvisioning($this->site->site(), $container, new FirstAdmin('grace@example.org', 'Grace', 'Hopper'), 'https://example.org/', true);
        Services::get($container, EventDispatcherInterface::class)->dispatch($event);
        $this->everyBlockId = (int) $event->shared('demo.page');
    }

    private function people(int $people): void
    {
        $container = $this->site->container();
        $admin = new User(self::ADMIN_EMAIL, 'Ada', 'Lovelace', 'Europe/London', new DateTimeImmutable($this->now));
        $admin->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable($this->now));
        $users = Services::get($container, UserRepository::class);
        $users->save($admin);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $admin->id(), $roles->findRole('admin') ?? throw new LogicException('No admin role.'));
        $this->adminId = (int) $admin->id();

        $roleIds = [];
        foreach (['editor', 'contributor', 'member'] as $role) {
            $roleIds[$role] = (int) ($roles->findRole($role)?->id() ?? throw new LogicException('No ' . $role . ' role.'));
        }
        $this->connection->transactional(function () use ($people, $roleIds): void {
            $before = $this->number('SELECT COALESCE(MAX(id), 0) FROM users');
            $insert = new BulkInsert($this->connection, 'users', ['email', 'status', 'first_name', 'last_name', 'timezone', 'created_at', 'updated_at', 'admin_reduced_motion', 'admin_larger_text'], ['admin_reduced_motion' => ParameterType::BOOLEAN, 'admin_larger_text' => ParameterType::BOOLEAN]);
            for ($n = 1; $n < $people; ++$n) {
                $insert->add([
                    'email' => sprintf('person%04d@example.org', $n),
                    'status' => $n % 40 === 0 ? 'pending' : 'active',
                    'first_name' => self::FIRST_NAMES[$n % count(self::FIRST_NAMES)],
                    'last_name' => self::LAST_NAMES[$n % count(self::LAST_NAMES)],
                    'timezone' => 'Europe/London',
                    'created_at' => $this->time($n),
                    'updated_at' => $this->time($n),
                    'admin_reduced_motion' => false,
                    'admin_larger_text' => false,
                ]);
            }
            $insert->flush();
            $roles = new BulkInsert($this->connection, 'user_role', ['user_id', 'role_id']);
            foreach ($this->idsAfter('users', $before) as $n => $id) {
                $roles->add(['user_id' => $id, 'role_id' => $roleIds[match ($n % 10) {
                    0 => 'editor',
                    1, 2 => 'contributor',
                    default => 'member',
                }]]);
            }
            $roles->flush();
        });
    }

    private function media(int $media): void
    {
        $this->connection->transactional(function () use ($media): void {
            $before = $this->number('SELECT COALESCE(MAX(id), 0) FROM media');
            $insert = new BulkInsert($this->connection, 'media', ['storage_key', 'checksum', 'kind', 'mime_type', 'extension', 'file_name', 'original_name', 'size', 'width', 'height', 'variants', 'alt', 'caption', 'published', 'uploaded_by', 'created_at', 'updated_at'], ['published' => ParameterType::BOOLEAN]);
            for ($n = 1; $n <= $media; ++$n) {
                $insert->add([
                    'storage_key' => md5('large-site-media-' . $n),
                    'checksum' => hash('sha256', 'large-site-media-' . $n),
                    'kind' => 'image',
                    'mime_type' => 'image/jpeg',
                    'extension' => 'jpg',
                    'file_name' => sprintf('photo-%04d.jpg', $n),
                    'original_name' => sprintf('Photo %d.jpg', $n),
                    'size' => 40_000 + $this->text->number(200_000),
                    'width' => 1600,
                    'height' => 1067,
                    'variants' => '[320,640,960,1280]',
                    'alt' => json_encode(['en-GB' => $this->text->sentence('en-GB', 8), 'pt-PT' => $this->text->sentence('pt-PT', 8)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'caption' => '[]',
                    'published' => true,
                    'uploaded_by' => $this->adminId,
                    'created_at' => $this->time($n * 7),
                    'updated_at' => $this->time($n * 7),
                ]);
            }
            $insert->flush();
            $this->mediaIds = $this->idsAfter('media', $before);
        });
    }

    private function pages(int $pages): void
    {
        $remaining = $pages - $this->count('pages') - count(self::SECTIONS);
        if ($remaining < count(self::SECTIONS) * 6) {
            throw new LogicException(sprintf('A large site needs at least %d pages.', $this->count('pages') + count(self::SECTIONS) * 7));
        }
        $events = min(500, intdiv($remaining, 4));
        $rest = $remaining - $events;
        $levelOne = max(count(self::SECTIONS) * 5, intdiv($rest, 5));
        $levelTwo = $rest - $levelOne;

        $this->connection->transactional(function () use ($events, $levelOne, $levelTwo): void {
            $sort = $this->number('SELECT COALESCE(MAX(sort_order), 0) FROM pages WHERE parent_id IS NULL') + 1;
            $sections = [];
            foreach (self::SECTIONS as $index => [$en, $pt]) {
                $sections[] = ['parent' => null, 'sort' => $sort + $index, 'depth' => 0, 'titles' => ['en-GB' => $en, 'pt-PT' => $pt], 'paths' => ['en-GB' => '', 'pt-PT' => ''], 'section' => $index];
            }
            $sectionIds = $this->writeLevel($sections);

            $children = [];
            for ($n = 0; $n < $events; ++$n) {
                $children[] = $this->child($sectionIds[0], $sections[0], $n, 0);
            }
            for ($n = 0; $n < $levelOne; ++$n) {
                $section = 1 + $n % (count(self::SECTIONS) - 1);
                $children[] = $this->child($sectionIds[$section], $sections[$section], intdiv($n, count(self::SECTIONS) - 1), $section);
            }
            $childIds = $this->writeLevel($children);

            $grandchildren = [];
            $parents = array_slice($children, $events, null, false);
            $parentIds = array_slice($childIds, $events, null, false);
            for ($n = 0; $n < $levelTwo; ++$n) {
                $parent = $n % count($parents);
                $grandchildren[] = $this->child($parentIds[$parent], $parents[$parent], intdiv($n, count($parents)), $parents[$parent]['section']);
            }
            $this->writeLevel($grandchildren);
        });
    }

    /**
     * A page under another one: its titles, and the parent's addresses for its own.
     *
     * @param array{paths: array<string, string>, depth: int, section: int} $parent
     *
     * @return array{parent: int, sort: int, depth: int, titles: array<string, string>, paths: array<string, string>, section: int}
     */
    private function child(int $parentId, array $parent, int $sort, int $section): array
    {
        return [
            'parent' => $parentId,
            'sort' => $sort,
            'depth' => $parent['depth'] + 1,
            'titles' => ['en-GB' => $this->text->title('en-GB'), 'pt-PT' => $this->text->title('pt-PT')],
            'paths' => $parent['paths'],
            'section' => $section,
        ];
    }

    /**
     * Writes one level of the tree (pages, then both translations) and returns the new page ids in order.
     *
     * @param list<array{parent: int|null, sort: int, depth: int, titles: array<string, string>, paths: array<string, string>, section: int}> $pages
     *
     * @return list<int>
     */
    private function writeLevel(array &$pages): array
    {
        $before = $this->number('SELECT COALESCE(MAX(id), 0) FROM pages');
        $insert = new BulkInsert($this->connection, 'pages', ['parent_id', 'sort_order', 'tree_path', 'depth', 'author_id', 'state', 'is_public', 'layout', 'created_at', 'updated_at'], ['is_public' => ParameterType::BOOLEAN]);
        foreach ($pages as $n => $page) {
            $insert->add([
                'parent_id' => $page['parent'],
                'sort_order' => $page['sort'],
                'tree_path' => '',
                'depth' => $page['depth'],
                'author_id' => $this->adminId,
                'state' => $page['depth'] > 0 && $n % 50 === 7 ? 'draft' : 'published',
                'is_public' => !($page['depth'] > 0 && $n % 50 === 13),
                'layout' => 'default',
                'created_at' => $this->time($before + $n),
                'updated_at' => $this->time($before + $n),
            ]);
        }
        $insert->flush();
        $ids = $this->idsAfter('pages', $before);
        if (count($ids) !== count($pages)) {
            throw new LogicException('The pages written and the pages read back differ.');
        }

        // The tree path holds the page's own id: set it per parent, from the parent's path.
        $platform = $this->connection->getDatabasePlatform();
        $parents = array_unique(array_map(static fn (array $page): ?int => $page['parent'], $pages));
        foreach ($parents as $parent) {
            $prefix = $parent === null ? '/' : $this->scalar('SELECT tree_path FROM pages WHERE id = ?', [$parent]);
            $this->connection->executeStatement(
                sprintf('UPDATE pages SET tree_path = %s WHERE id > ? AND %s', $platform->getConcatExpression($this->connection->quote($prefix), 'id', "'/'"), $parent === null ? 'parent_id IS NULL' : 'parent_id = ?'),
                $parent === null ? [$before] : [$before, $parent],
            );
        }

        $translations = new BulkInsert($this->connection, 'page_translations', ['page_id', 'locale', 'title', 'slug', 'url_path', 'summary', 'description', 'blocks', 'updated_at', 'noindex', 'draft', 'exclude_from_site_search', 'machine_drafted'], ['noindex' => ParameterType::BOOLEAN, 'draft' => ParameterType::BOOLEAN, 'exclude_from_site_search' => ParameterType::BOOLEAN, 'machine_drafted' => ParameterType::BOOLEAN], 100);
        foreach (array_keys($pages) as $n) {
            $page = &$pages[$n];
            foreach (self::LOCALES as $locale) {
                $slug = $page['depth'] === 0 ? Slug::fromText($page['titles'][$locale]) : rtrim(substr(Slug::fromText($page['titles'][$locale]), 0, 50), '-') . '-' . $ids[$n];
                $path = ltrim($page['paths'][$locale] . '/' . $slug, '/');
                $page['paths'][$locale] = $path;
                $translations->add([
                    'page_id' => $ids[$n],
                    'locale' => $locale,
                    'title' => $page['titles'][$locale],
                    'slug' => $slug,
                    'url_path' => $path,
                    'summary' => $this->text->sentence($locale, 10),
                    'description' => $this->text->sentence($locale, 16),
                    'blocks' => json_encode($this->blocks($locale, $page, $ids[$n]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => $this->time($ids[$n]),
                    'noindex' => false,
                    'draft' => false,
                    'exclude_from_site_search' => false,
                    'machine_drafted' => false,
                ]);
            }
            if ($page['depth'] === 1 && $page['section'] > 0 && $page['section'] <= 12 && count($this->menuPages[$page['section']] ?? []) < 5) {
                $this->menuPages[$page['section']][] = $ids[$n];
            }
        }
        unset($page);
        $translations->flush();

        if ($pages !== [] && $pages[0]['depth'] === 0) {
            $this->sectionIds = $ids;
        }

        return $ids;
    }

    /**
     * A page's blocks: sections list their pages; the others take one of seven mixes in turn.
     *
     * @param 'en-GB'|'pt-PT'                 $locale
     * @param array{depth: int, section: int} $page
     *
     * @return list<array<string, mixed>>
     */
    private function blocks(string $locale, array $page, int $id): array
    {
        $text = fn (int $paragraphs): array => ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => $this->text->paragraphs($locale, $paragraphs)]];
        $heading = fn (): array => ['type' => 'heading', 'version' => 1, 'data' => ['text' => $this->text->title($locale), 'level' => 2]];
        $picture = fn (): int => $this->mediaIds[$this->text->number(count($this->mediaIds))];
        if ($page['depth'] === 0) {
            return [$text(1), ['type' => 'page_list', 'version' => 1, 'data' => ['source' => 'pages_under_a_page', 'count' => 12, 'show_summaries' => true], 'styles' => ['variant' => 'cards']]];
        }

        return match ($id % 7) {
            0 => [$heading(), $text(2), ['type' => 'image', 'version' => 1, 'data' => ['media' => $picture(), 'alt' => $this->text->sentence($locale, 6), 'caption' => $this->text->sentence($locale, 5)]], $text(1)],
            1 => [$text(2), ['type' => 'list', 'version' => 1, 'data' => ['style' => 'bulleted', 'items' => [['text' => $this->text->words($locale, 4)], ['text' => $this->text->words($locale, 5)], ['text' => $this->text->words($locale, 3)]]]], ['type' => 'quote', 'version' => 1, 'data' => ['text' => $this->text->sentence($locale, 14), 'name' => 'Amina Yusuf']], $text(1)],
            2 => [$heading(), $text(1), ['type' => 'table', 'version' => 1, 'data' => ['caption' => $this->text->title($locale), 'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Closes', 'align' => 'end']], 'rows' => [
                ['cells' => [['html' => 'Monday'], ['html' => '10:00'], ['html' => '18:00']]],
                ['cells' => [['html' => 'Saturday'], ['html' => '10:00'], ['html' => '16:00']]],
                ['cells' => [['html' => 'Sunday'], ['html' => '<strong>Closed</strong>'], []]],
            ]]], ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'info', 'html' => '<p>' . $this->text->sentence($locale, 10) . '</p>']]],
            3 => [$text(2), ['type' => 'faq', 'version' => 1, 'data' => ['items' => [
                ['question' => $this->text->sentence($locale, 6), 'answer' => '<p>' . $this->text->sentence($locale, 12) . '</p>'],
                ['question' => $this->text->sentence($locale, 7), 'answer' => '<p>' . $this->text->sentence($locale, 10) . '</p>'],
            ]]], ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => $this->text->title($locale), 'url' => '/', 'style' => 'primary']]],
            4 => [['type' => 'hero', 'version' => 1, 'data' => ['heading' => $this->text->title($locale), 'lead' => $this->text->sentence($locale, 8), 'layout' => 'image_end', 'media' => $picture(), 'alt' => $this->text->sentence($locale, 6)]], $text(1), ['type' => 'gallery', 'version' => 1, 'data' => ['images' => [
                ['media' => $picture(), 'alt' => $this->text->sentence($locale, 5)],
                ['media' => $picture(), 'alt' => $this->text->sentence($locale, 5)],
                ['media' => $picture(), 'decorative' => true],
            ]]], ['type' => 'button_group', 'version' => 1, 'data' => ['buttons' => [['text' => $this->text->title($locale), 'url' => '/', 'style' => 'primary'], ['text' => $this->text->title($locale), 'url' => '/search', 'style' => 'secondary']]]]],
            5 => [$text(1), ['type' => 'accordion', 'version' => 1, 'data' => ['items' => [
                ['title' => $this->text->title($locale), 'html' => '<p>' . $this->text->sentence($locale, 12) . '</p>'],
                ['title' => $this->text->title($locale), 'html' => '<p>' . $this->text->sentence($locale, 9) . '</p>'],
            ]]], ['type' => 'code', 'version' => 1, 'data' => ['variants' => [['language' => 'php', 'code' => "<?php\n\necho 'Hello';"]]]], ['type' => 'divider', 'version' => 1, 'data' => []], $text(1)],
            default => [$heading(), ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [$text(1)]], ['blocks' => [$text(1)]]]]], ['type' => 'spacer', 'version' => 1, 'data' => ['size' => 'small']], $text(1)],
        };
    }

    private function menus(): void
    {
        $this->connection->transactional(function (): void {
            foreach (['main' => range(1, 6), 'footer' => range(7, 12)] as $menu => $sections) {
                $sort = $this->number('SELECT COALESCE(MAX(sort_order), 0) FROM menu_items WHERE menu = ? AND parent_id IS NULL', [$menu]) + 1;
                $before = $this->number('SELECT COALESCE(MAX(id), 0) FROM menu_items');
                $top = new BulkInsert($this->connection, 'menu_items', ['menu', 'sort_order', 'page_id', 'members_only'], ['members_only' => ParameterType::BOOLEAN]);
                foreach ($sections as $n => $section) {
                    $top->add(['menu' => $menu, 'sort_order' => $sort + $n, 'page_id' => $this->sectionIds[$section], 'members_only' => false]);
                }
                $top->flush();
                if ($menu !== 'main') {
                    continue;
                }
                $items = new BulkInsert($this->connection, 'menu_items', ['menu', 'parent_id', 'sort_order', 'page_id', 'members_only'], ['members_only' => ParameterType::BOOLEAN]);
                foreach ($this->idsAfter('menu_items', $before) as $n => $parent) {
                    foreach ($this->menuPages[$sections[$n]] ?? [] as $sortOrder => $page) {
                        $items->add(['menu' => $menu, 'parent_id' => $parent, 'sort_order' => $sortOrder, 'page_id' => $page, 'members_only' => false]);
                    }
                }
                $items->flush();
            }
        });
    }

    private function reindex(): void
    {
        $this->connection->transactional(fn () => Services::get($this->site->container(), SearchIndex::class)->reindex());
    }

    /**
     * The one number a query answers.
     *
     * @param list<mixed> $params
     */
    private function number(string $sql, array $params = []): int
    {
        $value = $this->connection->fetchOne($sql, $params);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * The one text a query answers.
     *
     * @param list<mixed> $params
     */
    private function scalar(string $sql, array $params = []): string
    {
        $value = $this->connection->fetchOne($sql, $params);

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The address of a page in a language, with its leading slash (without the language prefix).
     */
    public function path(int $pageId, string $locale = 'en-GB'): string
    {
        return '/' . $this->scalar('SELECT url_path FROM page_translations WHERE locale = ? AND page_id = ?', [$locale, $pageId]);
    }

    /**
     * Adds a page with many blocks at the top level (H-2.9: the editor on a long page) and returns its id. Written
     * through the page editor, so it is a page as the admin makes it, and the next request starts afresh.
     */
    public function longPage(int $blocks = 200): int
    {
        $container = $this->site->container();
        $page = Services::get($container, PageEditor::class)->create('en-GB', new PageContent('A very long page', 'a-very-long-page', 'A page with many blocks.', 'A page with many blocks, for the editor at scale.', ManyBlocks::blocks($blocks, $this->mediaIds[0] ?? null)), null, $this->adminId);
        Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict('demo');

        return (int) $page->id();
    }

    /**
     * The id of one of the 20 sections at the top (0 is *Events*, with its 500 pages).
     */
    public function sectionId(int $index): int
    {
        return $this->sectionIds[$index] ?? throw new LogicException(sprintf('There is no section %d.', $index));
    }

    /**
     * The first published, public page two levels down.
     */
    public function deepPage(): int
    {
        return $this->number("SELECT id FROM pages WHERE depth = 2 AND state = 'published' AND is_public = ? ORDER BY id", [true]);
    }

    /**
     * How many rows a query counts.
     *
     * @param list<mixed> $params
     */
    public function countOf(string $sql, array $params = []): int
    {
        return $this->number($sql, $params);
    }

    /**
     * @return list<int> the ids above $before, in the order they were written
     */
    private function idsAfter(string $table, int $before): array
    {
        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE id > ? ORDER BY id', $table), [$before]));
    }

    /**
     * A time before the fixture's "now", $minutes × 37 minutes back, so lists sorted by date have an order.
     */
    private function time(int $minutes): string
    {
        return new DateTimeImmutable($this->now)->modify(sprintf('-%d minutes', $minutes * 37))->format('Y-m-d H:i:s');
    }
}
