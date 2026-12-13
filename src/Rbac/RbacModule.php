<?php

declare(strict_types=1);

namespace SightPress\Core\Rbac;

use SightPress\Core\Rbac\Privacy\RoleData;
use SightPress\Core\Rbac\Contract\Authorizer;
use SightPress\Core\Rbac\Contract\PermissionHolders;
use SightPress\Core\Rbac\Contract\PermissionLookup;
use SightPress\Core\Rbac\Contract\RoleGrants;
use SightPress\Core\Rbac\Contract\Roles;
use SightPress\Core\Rbac\Contract\SignUpRoles;
use SightPress\Core\Rbac\Provisioning\SeedRoles;
use SightPress\Core\Site\Contract\SiteMigrated;
use SightPress\Core\Site\Contract\SiteProvisioning;
use SightPress\Module\Event\SiteModuleChanged;
use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\ModuleRequirement;

/**
 * Roles and permissions: core's permission catalogue, the RBAC tables, the seeder, the guardrails (D9, D24,
 * ADR-0014) and the {@see Authorizer} with its voters. Always on.
 */
final class RbacModule implements ModuleInterface
{
    public const string ID = 'rbac';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            self::ID,
            '0.1.0',
            [new ModuleRequirement('site', '^0.1'), new ModuleRequirement('user', '^0.1')],
            required: true,
        );
    }

    public function register(ModuleRegistrar $registrar): void
    {
        foreach (CorePermissions::all() as $permission) {
            $registrar->permissions()->add($permission);
        }
        $registrar->migrations()->add(new RbacMigrations());
        $registrar->services()->autowire(RoleData::class);
        $registrar->privacy()->addProvider(RoleData::class);
        $registrar->services()->autowire(RoleRepository::class, public: true);
        $registrar->services()->autowire(RoleRepository::class, PermissionLookup::class, public: true);
        $registrar->services()->autowire(RoleRepository::class, PermissionHolders::class, public: true);
        $registrar->services()->autowire(RegistrationRole::class, public: true);
        $registrar->services()->autowire(RegistrationRole::class, SignUpRoles::class, public: true);
        $registrar->services()->autowire(RoleManager::class, public: true);
        $registrar->services()->autowire(RoleAdministration::class, Roles::class, public: true);
        $registrar->services()->autowire(RoleGrantPolicy::class, RoleGrants::class, public: true);
        $registrar->services()->autowire(RbacSeeder::class, public: true);
        $registrar->subscribers()->listen(SiteProvisioning::class, SeedRoles::class, SiteProvisioning::ROLES);
        $registrar->services()->autowire(SeedOnModuleEnabled::class);
        $registrar->subscribers()->listen(SiteModuleChanged::class, SeedOnModuleEnabled::class);
        // An existing site gets the permissions a new release adds when it is migrated (H-1.2 upgrade check).
        $registrar->subscribers()->listen(SiteMigrated::class, SeedAfterMigrations::class);
        // Permissions are read from the read cache (H-2.3): any change to roles forgets them.
        $registrar->services()->autowire(ForgetPermissions::class);
        $registrar->subscribers()->listen(\SightPress\Module\Event\RoleChanged::class, ForgetPermissions::class);
        $registrar->subscribers()->listen(Contract\RoleEdited::class, ForgetPermissions::class);
        $registrar->services()->factory(
            Authorizer::class,
            static fn (): Authorizer => new VoterAuthorizer([new PageVoter()]),
            public: true,
        );
    }
}
