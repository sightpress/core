<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Security;

use Acme\Events\EventsModule;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Entity\Media;
use SightPress\Core\Media\MediaFormat;
use SightPress\Core\Media\MediaRepository;
use SightPress\Core\Menu\Contract\MenuName;
use SightPress\Core\Menu\MenuEditor;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Module\Registered;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Rbac\Contract\AdminAccessMiddleware;
use SightPress\Core\Rbac\Entity\Role;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Routing\Route;

/**
 * The route-permission table (H-1.2, ADR-0094 area 3): every route of core's modules and of an installed module
 * (the `acme/events` fixture) is listed here with what guards it, and every console command with why it needs no
 * permission. A new route or command fails this test until it is added to the table, so nobody adds an address
 * without deciding who may use it.
 *
 * The table is then checked against the running kernel, not only against the route definitions: signed-out visitors
 * are sent to sign in from every guarded route, members are refused every admin route, someone with only
 * `admin.access` is refused every admin route that needs more, and someone with the listed permission gets through.
 */
#[CoversNothing]
final class RoutePermissionTableTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    /** Anyone may use the route, signed in or not; the reason says why. */
    private const string PUBLIC = 'public';

    /** The route is for a signed-in person's own account; the handler sends anyone else to sign in. */
    private const string OWN_ACCOUNT = 'own account';

    /**
     * An admin screen: `admin.access` (the route's {@see AdminAccessMiddleware} or `permission` under `/admin`) and,
     * in the handler or the route's `permission`, one of the listed permissions (none: `admin.access` is enough).
     */
    private const string ADMIN = 'admin';

    /**
     * Every route by name: [kind, the permissions an admin route needs (any one of them; `a+b` needs both), the route's own
     * `permission` if it has one, or the reason a route is public or for one's own account].
     *
     * @var array<string, array{0: string, 1: list<string>|string, 2?: string}>
     */
    private const array ROUTES = [
        // Signing in, signing up and coming back: before anyone is known.
        'auth.login' => [self::PUBLIC, 'the sign-in form'],
        'auth.logout' => [self::PUBLIC, 'signing out; does nothing for a visitor who is not signed in'],
        'auth.forgot' => [self::PUBLIC, 'asking for a password reset code'],
        'auth.forgot.code' => [self::PUBLIC, 'entering the reset code sent to the address the visitor gave'],
        'auth.password' => [self::PUBLIC, 'choosing a new password after a checked reset code (code session)'],
        'auth.setup' => [self::PUBLIC, 'an admin created with site:user:create-admin sets a password with the setup code'],
        'auth.register' => [self::PUBLIC, 'sign-up, refused unless the site lets people sign up'],
        'auth.register.code' => [self::PUBLIC, 'entering the sign-up code (code session)'],
        'people.invitation' => [self::PUBLIC, 'entering an invitation code'],
        'people.invitation.account' => [self::PUBLIC, 'creating the invited account after a checked code (code session)'],
        'auth.confirm' => [self::PUBLIC, 'two-step confirmation of a held change; only for the session that holds one'],
        'auth.confirm.continue' => [self::PUBLIC, 'sends the held change on after confirmation; only for the session that holds one'],
        // The public site and its files.
        'page.home' => [self::PUBLIC, 'the home page; PublicPageHandler shows only what the visitor may view'],
        'page.show' => [self::PUBLIC, 'public pages; PublicPageHandler shows only what the visitor may view'],
        'search.results' => [self::PUBLIC, 'site search; members-only pages only for signed-in people'],
        'search.results_locale' => [self::PUBLIC, 'site search in a language'],
        'contact.form' => [self::PUBLIC, 'the contact form, with a signed form token instead of a session'],
        'media.file' => [self::PUBLIC, 'media files; MediaFileHandler checks the signature or that the file is public'],
        'media.variant' => [self::PUBLIC, 'resized images; same checks as media.file'],
        'media.request_too_large' => [self::PUBLIC, 'the "file too large" page a refused upload lands on'],
        'theme.asset' => [self::PUBLIC, 'theme CSS, fonts and pictures'],
        'user.avatar' => [self::PUBLIC, 'profile pictures, shown next to what people wrote'],
        'branding.favicon_ico' => [self::PUBLIC, 'site icon'],
        'branding.apple_touch_icon_png' => [self::PUBLIC, 'site icon'],
        'branding.icon_svg' => [self::PUBLIC, 'site icon'],
        'branding.icon_192_png' => [self::PUBLIC, 'site icon'],
        'branding.icon_512_png' => [self::PUBLIC, 'site icon'],
        'branding.file' => [self::PUBLIC, 'logo and share image'],
        'branding.manifest' => [self::PUBLIC, 'web app manifest'],
        'seo.sitemap' => [self::PUBLIC, 'sitemap for search engines'],
        'seo.sitemap_locale' => [self::PUBLIC, 'sitemap of one language'],
        'seo.robots' => [self::PUBLIC, 'robots.txt'],
        'seo.llms' => [self::PUBLIC, 'llms.txt'],
        'seo.llms_full' => [self::PUBLIC, 'llms-full.txt'],
        'seo.indexnow_key' => [self::PUBLIC, 'the IndexNow key file search engines read to trust the site\'s pings'],
        'sms.webhook' => [self::PUBLIC, 'delivery receipts from the SMS provider, checked by its signature'],
        'acme.events.show' => [self::PUBLIC, 'the fixture module\'s public event page'],
        'acme.events.calendar' => [self::PUBLIC, 'the fixture module\'s public calendar, the same for every visitor'],
        // My account: the signed-in person's own data.
        'user.account' => [self::OWN_ACCOUNT, 'My account'],
        'user.account.picture' => [self::OWN_ACCOUNT, 'own profile picture'],
        'user.account.picture.remove' => [self::OWN_ACCOUNT, 'own profile picture'],
        'user.account.language' => [self::OWN_ACCOUNT, 'own language'],
        'user.account.preferences' => [self::OWN_ACCOUNT, 'own admin preferences (staff only)'],
        'auth.account.password' => [self::OWN_ACCOUNT, 'own password'],
        'auth.account.email' => [self::OWN_ACCOUNT, 'own email address'],
        'auth.account.email.code' => [self::OWN_ACCOUNT, 'own email address'],
        'auth.account.phone' => [self::OWN_ACCOUNT, 'own mobile number'],
        'auth.account.phone.code' => [self::OWN_ACCOUNT, 'own mobile number'],
        'privacy.your_data' => [self::OWN_ACCOUNT, 'download your data'],
        'privacy.download' => [self::OWN_ACCOUNT, 'own export ZIP'],
        'privacy.delete_account' => [self::OWN_ACCOUNT, 'delete own account'],
        // The admin panel.
        'admin.dashboard' => [self::ADMIN, []],
        'admin.settings' => [self::ADMIN, ['settings.manage']],
        'admin.storage' => [self::ADMIN, ['settings.manage']],
        'admin.server_notice.hide' => [self::ADMIN, ['settings.manage']],
        'admin.languages' => [self::ADMIN, ['settings.manage']],
        'admin.languages.remove' => [self::ADMIN, ['settings.manage']],
        'cache.settings' => [self::ADMIN, ['cache.manage']],
        'security.settings' => [self::ADMIN, ['security.manage']],
        'theme.appearance' => [self::ADMIN, ['theme.apply']],
        'theme.colours' => [self::ADMIN, ['theme.apply']],
        'branding.admin' => [self::ADMIN, ['settings.manage']],
        'media_admin.library' => [self::ADMIN, ['media.upload']],
        'media_admin.upload' => [self::ADMIN, ['media.upload']],
        'media_admin.uploads' => [self::ADMIN, ['media.upload']],
        'media_admin.uploads.session' => [self::ADMIN, ['media.upload']],
        'media_admin.direct' => [self::ADMIN, ['media.upload']],
        'media_admin.direct.session' => [self::ADMIN, ['media.upload']],
        'media_admin.direct.urls' => [self::ADMIN, ['media.upload']],
        'media_admin.direct.complete' => [self::ADMIN, ['media.upload']],
        'media_admin.item' => [self::ADMIN, ['media.upload']],
        'media_admin.captions' => [self::ADMIN, ['media.upload']],
        // Deleting someone else's or a published file also needs media.publish; one's own unpublished upload doesn't.
        'media_admin.delete' => [self::ADMIN, ['media.upload+media.publish']],
        'page_admin.list' => [self::ADMIN, ['page.edit.own', 'page.edit.any', 'page.publish']],
        'page_admin.new' => [self::ADMIN, ['page.create']],
        'page_admin.edit' => [self::ADMIN, ['page.edit.any']],
        'page_admin.document' => [self::ADMIN, ['page.edit.any']],
        'page_admin.translations' => [self::ADMIN, ['page.edit.any']],
        'page_admin.workflow' => [self::ADMIN, ['page.edit.any']],
        'page_admin.operations' => [self::ADMIN, ['page.edit.any']],
        'page_admin.delete' => [self::ADMIN, ['page.edit.any+page.delete']],
        'page_admin.revisions' => [self::ADMIN, ['page.edit.any']],
        'page_admin.revision' => [self::ADMIN, ['page.edit.any']],
        'page_admin.schedule' => [self::ADMIN, ['page.edit.any+page.publish']],
        'page_admin.redirects' => [self::ADMIN, ['page.edit.any']],
        'menu.admin' => [self::ADMIN, ['menu.manage']],
        'menu.item' => [self::ADMIN, ['menu.manage']],
        'people.users' => [self::ADMIN, ['user.manage']],
        'people.user' => [self::ADMIN, ['user.manage']],
        'people.user.status' => [self::ADMIN, ['user.manage']],
        'people.user.phone' => [self::ADMIN, ['user.manage']],
        'people.invite' => [self::ADMIN, ['user.invite']],
        'people.sign_up' => [self::ADMIN, ['settings.manage']],
        'people.roles' => [self::ADMIN, ['role.manage']],
        'people.role.new' => [self::ADMIN, ['role.manage']],
        'people.role' => [self::ADMIN, ['role.manage']],
        'people.role.delete' => [self::ADMIN, ['role.manage']],
        'privacy.delete_user' => [self::ADMIN, ['privacy.manage', 'user.manage']],
        'privacy.user_data' => [self::ADMIN, ['privacy.manage', 'user.manage']],
        'privacy.settings' => [self::ADMIN, ['privacy.manage']],
        'privacy.policy' => [self::ADMIN, ['privacy.manage', 'settings.manage']],
        'privacy.record' => [self::ADMIN, ['privacy.manage']],
        'privacy.record.csv' => [self::ADMIN, ['privacy.manage']],
        'features.list' => [self::ADMIN, ['module.manage']],
        'features.turn_off' => [self::ADMIN, ['module.manage']],
        'features.delete_data' => [self::ADMIN, ['module.manage']],
        'analytics.overview' => [self::ADMIN, ['analytics.view']],
        'analytics.download' => [self::ADMIN, ['analytics.view']],
        'analytics.retention' => [self::ADMIN, ['analytics.manage']],
        'analytics.delete' => [self::ADMIN, ['analytics.manage']],
        'assistant.settings' => [self::ADMIN, ['assistant.manage']],
        'assistant.test' => [self::ADMIN, ['assistant.manage']],
        'assistant.ask' => [self::ADMIN, ['assistant.use']],
        'assistant.translate' => [self::ADMIN, ['assistant.use+page.edit.any']],
        // Keeps a suggestion in the person's own session for a form they then check and save themselves.
        'assistant.insert' => [self::ADMIN, []],
        'sms.admin' => [self::ADMIN, ['sms.manage']],
        'audit.log' => [self::ADMIN, ['audit.view']],
        'audit.csv' => [self::ADMIN, ['audit.view']],
        'acme.events.admin' => [self::ADMIN, ['events.manage'], 'events.manage'],
        'acme.events.add' => [self::ADMIN, ['events.manage'], 'events.manage'],
    ];

    /**
     * Every console command, with why it has no permission: `bin/sightpress` runs on the server, so whoever runs it
     * already has the tenant's files, `.env` and databases (the operator in ADR-0094). Commands that change a site
     * write the audit log with the actor `cli`.
     *
     * @var array<string, string>
     */
    private const array COMMANDS = [
        'help' => 'Symfony Console: shows help',
        'list' => 'Symfony Console: lists commands',
        'completion' => 'Symfony Console: prints the shell completion script',
        '_complete' => 'Symfony Console: answers shell completion',
        'site:registry:check' => 'operator: reads config/sites.php',
        'site:registry:upgrade' => 'operator: rewrites config/sites.php',
        'site:create' => 'operator: creates a site and its first admin',
        'site:list' => 'operator: lists the tenant\'s sites',
        'site:enable' => 'operator: site status',
        'site:disable' => 'operator: site status',
        'site:archive' => 'operator: site status',
        'site:delete' => 'operator: site status',
        'site:purge' => 'operator: removes a deleted site',
        'site:migrate' => 'operator: database migrations',
        'upgrade' => 'operator: database migrations and the update steps',
        'maintenance:on' => 'operator: closes the sites while they are updated',
        'maintenance:off' => 'operator: opens the sites again',
        'serve' => 'operator: starts PHP\'s built-in server on this computer, for trying SightPress',
        'site:db:change' => 'operator: the site\'s database',
        'site:storage:s3' => 'operator: the site\'s storage',
        'site:storage:migrate' => 'operator: the site\'s storage',
        'site:storage:provision' => 'operator: cloud accounts',
        'site:storage:cdn' => 'operator: the site\'s CDN',
        'site:locale:add' => 'operator: site languages',
        'site:locale:remove' => 'operator: site languages',
        'site:locale:default' => 'operator: site languages',
        'schedule:run' => 'operator: the scheduler (cron)',
        'cache:clear' => 'operator: the tenant\'s cache folder',
        'site:cache:clear' => 'operator: the site\'s page cache and read cache',
        'translations:check' => 'developer: checks language files, reads no site',
        'site:user:create-admin' => 'operator: recovery when no admin can sign in',
        'site:user:phone:reset' => 'operator: recovery after a lost phone',
        'site:user:export' => 'operator: a data subject request answered by the operator',
        'site:user:erase' => 'operator: a data subject request answered by the operator',
        'theme:validate' => 'operator: reads a theme folder',
        'theme:publish-assets' => 'operator: writes theme previews to the public folder',
        'theme:preview' => 'operator: writes a theme preview folder',
        'theme:list' => 'operator: installed themes',
        'site:theme:apply' => 'operator: site theme',
        'system:check' => 'operator: server limits',
        'site:media:limits' => 'operator: upload limits',
        'site:media:import' => 'operator: imports files already on the server',
        'site:media:uploads' => 'operator: large uploads in progress',
        'site:role:list' => 'operator: roles',
        'site:role:create' => 'operator: roles',
        'site:role:grant' => 'operator: roles',
        'site:role:revoke' => 'operator: roles',
        'site:role:delete' => 'operator: roles',
        'site:branding:set' => 'operator: branding files on the server',
        'site:branding:reset' => 'operator: branding',
        'site:branding:regenerate' => 'operator: branding',
        'site:seo:check' => 'operator: reads the site\'s pages',
        'site:module:list' => 'operator: modules',
        'site:module:enable' => 'operator: modules and their migrations',
        'site:module:disable' => 'operator: modules',
        'site:search:reindex' => 'operator: search index',
        'site:search:status' => 'operator: search index',
        'site:search' => 'operator: searches as an anonymous visitor would',
        'site:analytics:report' => 'operator: analytics',
        'site:analytics:purge' => 'operator: analytics',
        'site:assistant:set' => 'operator: AI provider key',
        'site:assistant:disable' => 'operator: AI provider key',
        'site:assistant:test' => 'operator: AI provider',
        'site:assistant:usage' => 'operator: AI usage',
        'assistant:ask' => 'operator: the site\'s AI assistant',
        'site:sms:set' => 'operator: SMS provider key',
        'site:sms:remove' => 'operator: SMS provider key',
        'site:sms:enable' => 'operator: SMS',
        'site:sms:disable' => 'operator: SMS',
        'site:sms:test' => 'operator: SMS provider',
        'site:privacy:purge' => 'operator: retention',
        'site:privacy:report' => 'operator: record of processing',
        'site:privacy:reapply-erasures' => 'operator: after restoring a backup',
    ];

    /** Routes for one's own account that answer "not found" rather than "sign in", so nothing is given away. */
    private const array NOT_FOUND_WHEN_SIGNED_OUT = [
        'privacy.download' => 'an export is only found by its owner: anyone else can\'t tell whether it exists',
    ];

    /**
     * Admin routes that refuse in a service rather than with a 403, with the refusal they show: the AI assistant
     * checks `assistant.use` and the roles chosen on its screen ({@see \SightPress\Core\Assistant\Assistant::mayUse()}),
     * and a translation draft needs a page the person may edit.
     */
    private const array REFUSED_BY_SERVICE = [
        'assistant.ask' => 'You can’t use the assistant for this.',
        'assistant.translate' => 'The translation can’t be started: the page changed, or you can’t change it now.',
    ];

    /** What the form sends for routes whose refusal comes after the form is read; filled with things that exist. */
    private const array BODIES = [
        'assistant.ask' => ['task' => 'rewrite', 'text' => 'Make this simpler.'],
        'assistant.translate' => ['page' => '{page}', 'from' => 'en-GB', 'to' => 'pt-PT'],
    ];

    /** Routes that answer "not found" to someone with the permission, because the test gives them nothing to act on. */
    private const array NOT_FOUND_FOR_HOLDERS = [
        'admin.languages.remove' => 'the site has one language, which can\'t be removed',
        'analytics.download' => 'no report is named',
        'features.turn_off' => 'no feature is named',
        'features.delete_data' => 'no feature is named',
        'media_admin.captions' => 'the file is a picture, which has no captions',
        'media_admin.direct.session' => 'no upload is in progress',
        'media_admin.direct.urls' => 'no upload is in progress',
        'media_admin.direct.complete' => 'no upload is in progress',
    ];

    /** Routes (or one method of a route) the "gets through" check skips, and why. */
    private const array NOT_CHECKED_FOR_HOLDERS = [
        'admin.storage POST' => 'refused to everyone while the tenant has no cloud provider to set up',
        'page_admin.delete' => 'only pages in the trash can be deleted for good',
        'assistant.ask' => 'also needs the role to be chosen on the AI assistant screen',
        'assistant.translate' => 'also needs the role to be chosen on the AI assistant screen',
    ];

    private static ?KernelSite $site = null;

    /** @var array<string, string> placeholder values for paths, filled in {@see setUp()} */
    private static array $values = [];

    private static int $requests = 0;

    /** @var array<string, Browser> */
    private static array $browsers = [];

    /**
     * A new site for every test: requests that get through change things (a role, a page, a file).
     */
    protected function setUp(): void
    {
        $site = new KernelSite(
            'route_table',
            extraModules: [new ModuleCandidate(new EventsModule(), 'acme/events', '*')],
            tenant: ['sms' => ['provider' => 'twilio', 'account' => 'AC' . str_repeat('0', 32), 'sender' => 'SightPress']],
            variables: ['SMS_API_KEY' => 'route-table-key'],
        );
        self::$site = $site;
        $container = $site->container();
        foreach (['search', 'analytics', 'assistant', 'sms'] as $optional) {
            Services::get($site->kernel->container(), SiteModules::class)->turnOn($site->site(), $optional, null);
        }
        Services::get($site->kernel->container(), SiteContainerFactory::class)->evict('demo');

        $target = self::user('target@example.org', 'editor');
        self::user('member@example.org', 'member');
        self::user('bare@example.org', self::role([]));

        $page = Services::get($container, PageEditor::class)->create('en-GB', new PageContent('Guarded', 'guarded', 'A page for the route table.'));
        $revision = Services::get($container, PageEditor::class)->save($page, 'en-GB', new PageContent('Guarded again', 'guarded', 'A second revision.'));
        $media = new Media(str_repeat('a', 32), str_repeat('b', 64), new MediaFormat('image/png', MediaKind::Image, 'png', 'PNG'), 'guarded.png', 'guarded.png', 10, null, null, [], 1, new DateTimeImmutable());
        Services::get($container, MediaRepository::class)->save($media);
        $item = Services::get($container, MenuEditor::class)->add(MenuName::Main, (int) $page->id());

        self::$values = [
            'page' => (string) $page->id(),
            'revision' => (string) $revision->id(),
            'media' => (string) $media->id(),
            'user' => (string) $target,
            'menu' => (string) $item->id(),
            'role' => 'editor',
        ];
    }

    protected function tearDown(): void
    {
        self::$site?->remove();
        self::$site = null;
        self::$browsers = [];
    }

    public function testEveryRouteIsInTheTableWithTheGuardItHas(): void
    {
        $routes = self::routes();
        self::assertSame([], array_values(array_diff(array_keys($routes), array_keys(self::ROUTES))), 'Routes missing from the table: decide who may use them and add them.');
        self::assertSame([], array_values(array_diff(array_keys(self::ROUTES), array_keys($routes))), 'The table lists routes that no longer exist.');

        foreach ($routes as $name => $route) {
            [$kind, $detail] = self::ROUTES[$name];
            $admin = $route->path === '/admin' || str_starts_with($route->path, '/admin/');
            $guarded = in_array(AdminAccessMiddleware::class, $route->middleware, true) || ($admin && $route->permission !== null);
            self::assertSame(self::ROUTES[$name][2] ?? null, $route->permission, sprintf('The permission of route "%s".', $name));
            if ($kind === self::ADMIN) {
                self::assertTrue($admin, sprintf('Admin route "%s" lives under /admin.', $name));
                self::assertTrue($guarded, sprintf('Admin route "%s" needs admin.access.', $name));
                self::assertIsArray($detail);
            } else {
                self::assertFalse($admin, sprintf('Every route under /admin is an admin route ("%s").', $name));
                self::assertFalse($guarded, sprintf('Route "%s" is listed as %s but needs admin.access.', $name, $kind));
                self::assertIsString($detail, sprintf('Say why route "%s" is %s.', $name, $kind));
            }
        }
    }

    public function testEveryCommandIsInTheTable(): void
    {
        $commands = array_keys(self::site()->kernel->console()->all());

        self::assertSame([], array_values(array_diff($commands, array_keys(self::COMMANDS))), 'Commands missing from the table: say why they need no permission.');
        self::assertSame([], array_values(array_diff(array_keys(self::COMMANDS), $commands)), 'The table lists commands that no longer exist.');
    }

    public function testSignedOutVisitorsAreSentToSignInFromEveryGuardedRoute(): void
    {
        $visitor = self::browser(null);
        $checked = 0;
        foreach (self::requests([self::ADMIN, self::OWN_ACCOUNT]) as [$name, $method, $path]) {
            $response = self::send($visitor, $name, $method, $path);
            if (isset(self::NOT_FOUND_WHEN_SIGNED_OUT[$name])) {
                self::assertSame(404, $response->getStatusCode(), sprintf('%s %s (%s) for a signed-out visitor.', $method, $path, $name));
                continue;
            }
            self::assertSame(303, $response->getStatusCode(), sprintf('%s %s (%s) for a signed-out visitor.', $method, $path, $name));
            self::assertStringStartsWith('/login?return=', $response->getHeaderLine('Location'), sprintf('%s %s (%s).', $method, $path, $name));
            ++$checked;
        }
        self::assertGreaterThan(100, $checked);
    }

    public function testMembersAreRefusedEveryAdminRoute(): void
    {
        $member = self::browser('member@example.org');
        foreach (self::requests([self::ADMIN]) as [$name, $method, $path]) {
            self::assertSame(403, self::send($member, $name, $method, $path)->getStatusCode(), sprintf('%s %s (%s) for a member.', $method, $path, $name));
        }
    }

    public function testStaffWithOnlyAdminAccessAreRefusedEveryScreenThatNeedsMore(): void
    {
        $bare = self::browser('bare@example.org');
        $wrong = [];
        foreach (self::requests([self::ADMIN]) as [$name, $method, $path]) {
            $response = self::send($bare, $name, $method, $path);
            $refused = self::refused($bare, $name, $response);
            if ($refused !== (self::ROUTES[$name][1] !== [])) {
                $wrong[] = sprintf('%s %s (%s): %d', $method, $path, $name, $response->getStatusCode());
            }
        }

        self::assertSame([], $wrong, 'Someone with only admin.access was refused a screen that needs nothing more, or let through one that does.');
    }

    public function testStaffWithTheListedPermissionGetThrough(): void
    {
        $wrong = [];
        $requests = self::requests([self::ADMIN]);
        // Requests that get through change things: deleting comes last, so nothing else finds its thing gone.
        usort($requests, static fn (array $a, array $b): int => str_ends_with($a[0], 'delete') <=> str_ends_with($b[0], 'delete'));
        foreach ($requests as [$name, $method, $path]) {
            $permissions = self::ROUTES[$name][1];
            if (!is_array($permissions) || $permissions === [] || isset(self::NOT_CHECKED_FOR_HOLDERS[$name . ' ' . $method]) || isset(self::NOT_CHECKED_FOR_HOLDERS[$name])) {
                continue;
            }
            // Every listed alternative on its own: a table entry nobody can use with it is as wrong as a missing one.
            foreach ($permissions as $permission) {
                $email = str_replace('+', '-', $permission) . '@example.org';
                self::user($email, self::role(explode('+', $permission)));
                $browser = self::browser($email);
                $response = self::send($browser, $name, $method, $path);
                $status = $response->getStatusCode();
                if ($status === 403 || ($status === 404 && !isset(self::NOT_FOUND_FOR_HOLDERS[$name])) || (isset(self::REFUSED_BY_SERVICE[$name]) && self::refused($browser, $name, $response))) {
                    $wrong[] = sprintf('%s %s (%s) with %s: %d', $method, $path, $name, $permission, $status);
                }
            }
        }

        self::assertSame([], $wrong, 'Refused although they have the permission the table lists.');
    }

    /**
     * Whether a response refuses the request: 403, a "not found" that hides the thing from someone who may not see it,
     * or the refusal a service gives (the AI assistant) on the page or the page it sends back to.
     */
    private static function refused(Browser $browser, string $name, ResponseInterface $response): bool
    {
        if (in_array($response->getStatusCode(), [403, 404], true)) {
            return true;
        }
        if (!isset(self::REFUSED_BY_SERVICE[$name])) {
            return false;
        }
        $page = (string) $response->getBody();
        if ($response->getStatusCode() === 303) {
            $next = $browser->request('GET', $response->getHeaderLine('Location'));
            // A page they can't open doesn't show the message: the dashboard does.
            $page = (string) ($next->getStatusCode() === 200 ? $next : $browser->request('GET', '/admin'))->getBody();
        }

        return str_contains(html_entity_decode($page, ENT_QUOTES | ENT_HTML5), self::REFUSED_BY_SERVICE[$name]);
    }

    /**
     * @return array<string, Route>
     */
    private static function routes(): array
    {
        $routes = [];
        foreach (self::site()->kernel->modules()->routes() as $registered) {
            self::assertInstanceOf(Registered::class, $registered);
            $routes[$registered->item->name] = $registered->item;
        }
        ksort($routes);

        return $routes;
    }

    /**
     * Every method of every route of the given kinds, with its placeholders filled with things that exist.
     *
     * @param list<string> $kinds
     *
     * @return list<array{string, string, string}> route name, method, path
     */
    private static function requests(array $kinds): array
    {
        $requests = [];
        foreach (self::routes() as $name => $route) {
            if (!in_array(self::ROUTES[$name][0], $kinds, true)) {
                continue;
            }
            foreach ($route->methods as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $requests[] = [$name, $method, self::path($route->path)];
            }
        }

        return $requests;
    }

    private static function path(string $pattern): string
    {
        $family = explode('/', $pattern)[2] ?? '';
        $path = preg_replace_callback('/\{([a-z]+)(?::[^{}]*(?:\{[^}]*\}[^{}]*)*)?\}/', static function (array $match) use ($family): string {
            return match ($match[1]) {
                'id' => match ($family) {
                    'pages' => self::$values['page'],
                    'media' => self::$values['media'],
                    'users' => self::$values['user'],
                    'menus' => self::$values['menu'],
                    default => '1',
                },
                'revision' => self::$values['revision'],
                'name' => self::$values['role'],
                'upload' => str_repeat('0', 32),
                'editor' => 'markdown',
                default => 'x',
            };
        }, $pattern);

        return (string) $path;
    }

    private static function send(Browser $browser, string $name, string $method, string $path): ResponseInterface
    {
        // A new client address for every request (a new IPv6 /64, which rate limits count as one client), so the
        // per-address rate limits never answer instead of the guard.
        $browser->address = self::address();
        if ($method === 'GET') {
            return $browser->request('GET', $path);
        }
        // A page with a form gives the session's CSRF token: the sign-in page for a visitor, My account for the rest.
        $page = (string) $browser->request('GET', array_search($browser, self::$browsers, true) === '' ? '/login' : '/account')->getBody();
        preg_match_all('/<input type="hidden" name="(csrf_[a-z]+)" value="([^"]+)">/', $page, $hidden, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(2, count($hidden), 'a page with a CSRF token');
        $fields = array_map(static fn (string $value): string => str_replace('{page}', self::$values['page'], $value), self::BODIES[$name] ?? []);
        $headers = [];
        foreach (array_slice($hidden, 0, 2) as [, $field, $value]) {
            $fields[$field] = html_entity_decode($value);
        }
        if ($method !== 'POST') {
            $headers = ['X-CSRF-Name' => (string) ($fields['csrf_name'] ?? ''), 'X-CSRF-Value' => (string) ($fields['csrf_value'] ?? '')];
            $fields = [];
        }

        return $browser->request($method, $path, $fields, $headers);
    }

    /** A client address in a /64 of its own. */
    private static function address(): string
    {
        ++self::$requests;

        return sprintf('2001:db8:%x:%x::1', intdiv(self::$requests, 0x10000), self::$requests % 0x10000);
    }

    private static function browser(?string $email): Browser
    {
        $key = $email ?? '';
        if (isset(self::$browsers[$key])) {
            return self::$browsers[$key];
        }
        $browser = new Browser(self::site()->kernel, 'https://example.org', self::address());
        if ($email !== null) {
            $response = $browser->submit('/login', ['email' => $email, 'password' => self::PASSWORD]);
            self::assertSame(303, $response->getStatusCode(), sprintf('%s signs in', $email));
        }

        return self::$browsers[$key] = $browser;
    }

    /**
     * A role with `admin.access` and the given permissions.
     *
     * @param list<string> $permissions
     */
    private static function role(array $permissions): string
    {
        $name = 'only_' . ($permissions === [] ? 'admin_access' : str_replace(['.', '+'], '_', implode('_', $permissions)));
        $roles = Services::get(self::site()->container(), RoleRepository::class);
        if ($roles->findRole($name) === null) {
            $role = new Role($name, $name);
            foreach (['admin.access', ...$permissions] as $permission) {
                $role->addPermission($roles->findPermission($permission) ?? throw new \LogicException(sprintf('No permission %s.', $permission)));
            }
            $roles->save($role);
        }

        return $name;
    }

    /**
     * Makes (once) an account with one role and returns its id.
     */
    private static function user(string $email, string $role): int
    {
        $container = self::site()->container();
        $users = Services::get($container, UserRepository::class);
        $existing = $users->findByEmail($email);
        if ($existing !== null) {
            return (int) $existing->id();
        }
        $now = new DateTimeImmutable();
        $user = new User($email, 'Route', 'Table', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        $users->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));

        return (int) $user->id();
    }

    private static function site(): KernelSite
    {
        return self::$site ?? throw new \LogicException('No site.');
    }
}
