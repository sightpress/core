<?php

declare(strict_types=1);

namespace SightPress\Core\Rbac;

use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\Contract\SiteMigrated;

/**
 * After `site:migrate` ({@see SiteMigrated}), the permissions a new release added are stored and given to the admin
 * role and their default roles, and a missing seeded role is made again ({@see RbacSeeder}). Grants that already
 * exist are never touched: a permission an admin took away from a role stays away.
 */
final readonly class SeedAfterMigrations
{
    public function __invoke(SiteMigrated $event): void
    {
        $report = Services::get($event->services, RbacSeeder::class)->seed();
        if ($report->addedPermissions !== []) {
            $event->report(sprintf(
                'added the permissions %s and gave them to the admin role and the roles they are for.',
                implode(', ', $report->addedPermissions),
            ));
        }
        if ($report->addedRoles !== []) {
            $event->report(sprintf('set up the missing roles %s.', implode(', ', $report->addedRoles)));
        }
        foreach ($report->skippedGrants as $skipped) {
            $event->report($skipped);
        }
    }
}
