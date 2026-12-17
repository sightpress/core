<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use SightPress\Core\Rbac\RoleName;
use SightPress\Module\Access\Permission;

/**
 * Every permission the modules register, with the built-in roles that get it on a new site (Admin gets every one)
 * and whether it may be given to the role of people who sign up.
 */
final readonly class Permissions
{
    public function __construct(private Workspace $workspace)
    {
    }

    public function markdown(): string
    {
        $byModule = [];
        foreach ($this->workspace->registry()->permissions() as $registered) {
            $byModule[$registered->module][$registered->item->name] = $registered->item;
        }

        $rows = [];
        foreach (Modules::sorted(array_keys($byModule)) as $module) {
            $permissions = $byModule[$module];
            ksort($permissions);
            foreach ($permissions as $permission) {
                $rows[] = [
                    Html::code($permission->name),
                    Html::text($permission->label),
                    Html::text($permission->description),
                    Html::text($this->roles($permission)),
                    $permission->allowedOnSignUp ? 'Yes' : 'No',
                    Html::code($module),
                ];
            }
        }

        return Html::table(
            'Permissions, and the built-in roles that have them on a new website',
            ['Permission', 'Name in the admin panel', 'What it allows', 'Built-in roles that have it', 'Can be given to people who sign up', 'Module'],
            $rows,
            ['', '', 'No description', 'Admin only', '', ''],
        );
    }

    private function roles(Permission $permission): string
    {
        $labels = [RoleName::ADMIN => 'Admin', RoleName::EDITOR => 'Editor', RoleName::CONTRIBUTOR => 'Contributor', RoleName::MEMBER => 'Member'];
        $roles = ['Admin'];
        foreach ($permission->defaultRoles as $role) {
            if ($role !== RoleName::ADMIN) {
                $roles[] = $labels[$role] ?? $role;
            }
        }

        return implode(', ', array_unique($roles));
    }
}
