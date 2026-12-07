<?php

declare(strict_types=1);

namespace SightPress\Core\Rbac;

/**
 * After any change to roles or who has them ({@see \SightPress\Module\Event\RoleChanged},
 * {@see \SightPress\Core\Rbac\Contract\RoleEdited}), nobody's permissions are read from the cache any more (H-2.3).
 */
final readonly class ForgetPermissions
{
    public function __construct(private RoleRepository $roles)
    {
    }

    public function __invoke(object $event): void
    {
        $this->roles->forget();
    }
}
