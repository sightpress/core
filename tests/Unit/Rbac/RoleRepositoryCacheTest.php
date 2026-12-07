<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Rbac;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Rbac\ForgetPermissions;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\MemoryReadCache;
use SightPress\Module\Event\RoleChanged;

#[CoversClass(RoleRepository::class)]
#[CoversClass(ForgetPermissions::class)]
#[UsesNamespace('SightPress\Core')]
final class RoleRepositoryCacheTest extends TestCase
{
    public function testPermissionsAreReadOnceAndForgottenOnAnyChange(): void
    {
        $database = new CoreSiteDatabase();
        $database->seeder()->seed();
        $database->roles()->assign(7, $database->roles()->findRole('editor') ?? self::fail('editor'));
        $cache = new MemoryReadCache();
        $roles = new RoleRepository($database->entityManager, $cache);

        $editor = $roles->permissionNamesOf(7);
        self::assertSame($editor, $roles->permissionNamesOf(7));
        self::assertSame(1, $cache->computed);

        $roles->assign(7, $roles->findRole('member') ?? self::fail('member'));
        self::assertNotSame($editor, $roles->permissionNamesOf(7), 'a new role shows at once');
        self::assertSame(2, $cache->computed);

        new ForgetPermissions($roles)(new RoleChanged(7, null, 'member', 'editor'));
        $roles->permissionNamesOf(7);
        self::assertSame(3, $cache->computed, 'a role event forgets them');

        $roles->save();
        $roles->permissionNamesOf(7);
        $roles->remove($roles->findRole('member') ?? self::fail('member'));
        $roles->permissionNamesOf(7);
        self::assertSame(5, $cache->computed);
    }
}
