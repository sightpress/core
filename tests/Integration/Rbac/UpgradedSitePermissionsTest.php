<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Rbac;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Cache\Http\PerformanceSettingsHandler;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Rbac\RoleManager;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * The 0.7.0 upgrade check (H-1.2): a site made before a release added a permission gets it from `site:migrate`, even
 * when its database has every migration already. The admin role gets it, and a grant an admin took away from
 * another role stays away.
 */
#[CoversNothing]
final class UpgradedSitePermissionsTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('permupgrade');
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('admin') ?? throw new \LogicException('admin'));
        // An admin took publishing away from editors.
        Services::get($container, RoleManager::class)->revoke($roles->findRole('editor') ?? throw new \LogicException('editor'), 'page.publish');

        // The site as 0.6 left it: no cache.manage, granted to nobody.
        $connection = Services::get($container, Connection::class);
        $connection->delete('role_permission', ['permission_name' => PerformanceSettingsHandler::PERMISSION]);
        $connection->delete('permissions', ['name' => PerformanceSettingsHandler::PERMISSION]);
        $roles->forget();
        Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testSiteMigrateGivesTheAdminRoleTheNewPermission(): void
    {
        $ada = new Browser($this->site->kernel, 'https://example.org');
        $ada->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);
        self::assertSame(403, $ada->request('GET', PerformanceSettingsHandler::PATH)->getStatusCode(), 'the site is at the 0.6 permissions');
        self::assertStringNotContainsString('href="' . PerformanceSettingsHandler::PATH . '"', (string) $ada->request('GET', '/admin/settings')->getBody());

        $application = $this->site->kernel->console();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'site:migrate', 'slug' => 'demo'], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $status, $tester->getErrorOutput());
        self::assertSame(
            "demo: already up to date.\ndemo: added the permissions cache.manage and gave them to the admin role and the roles they are for.\n",
            $tester->getDisplay(),
        );

        $performance = $ada->request('GET', PerformanceSettingsHandler::PATH);
        self::assertSame(200, $performance->getStatusCode());
        self::assertStringContainsString('href="' . PerformanceSettingsHandler::PATH . '"', (string) $ada->request('GET', '/admin/settings')->getBody(), 'the Performance menu item is back');

        $roles = Services::get($this->site->container(), RoleRepository::class);
        self::assertNotContains('page.publish', $roles->findRole('editor')?->permissionNames() ?? [], 'a grant an admin took away stays away');
        self::assertNotContains(PerformanceSettingsHandler::PERMISSION, $roles->findRole('editor')?->permissionNames() ?? [], 'only the roles the permission is for get it');

        // Running it again changes nothing.
        $tester->run(['command' => 'site:migrate', 'slug' => 'demo'], ['capture_stderr_separately' => true]);
        self::assertSame("demo: already up to date.\n", $tester->getDisplay());
    }
}
