<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Rbac;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Rbac\RbacSeeder;
use SightPress\Core\Rbac\SeedAfterMigrations;
use SightPress\Core\Site\Contract\SiteMigrated;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\FakeModule;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Module\Access\Permission;
use SightPress\Module\ModuleRegistrar;

#[CoversClass(SeedAfterMigrations::class)]
#[CoversClass(SiteMigrated::class)]
#[UsesNamespace('SightPress\Core')]
final class SeedAfterMigrationsTest extends TestCase
{
    public function testAMigratedSiteGetsWhatIsMissingAndSaysWhat(): void
    {
        $database = new CoreSiteDatabase([new ModuleCandidate(new FakeModule('acme', register: static function (ModuleRegistrar $registrar): void {
            $registrar->permissions()->add(new Permission('acme.read', 'Read', defaultRoles: ['ghost']));
        }), 'acme/module')]);
        $services = new ArrayContainer([RbacSeeder::class => $database->seeder()]);

        $event = new SiteMigrated(SiteFixture::site(), $services, ['V1']);
        new SeedAfterMigrations()($event);

        self::assertSame(['V1'], $event->versions);
        self::assertCount(3, $event->lines());
        self::assertStringStartsWith('added the permissions ', $event->lines()[0]);
        self::assertStringContainsString(', acme.read and gave them to the admin role and the roles they are for.', $event->lines()[0]);
        self::assertSame('set up the missing roles admin, editor, contributor, member.', $event->lines()[1]);
        self::assertSame('"acme.read" was not given to "ghost": there is no such role.', $event->lines()[2]);
        self::assertTrue($database->roles()->findRole('admin')?->hasPermission('acme.read'));

        $again = new SiteMigrated(SiteFixture::site(), $services);
        new SeedAfterMigrations()($again);
        self::assertSame([], $again->lines(), 'nothing is missing the second time');
        self::assertSame([], $again->versions);
    }
}
