<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Module\Privacy\UserRef;

/**
 * Signs a person out everywhere: their sessions in whichever store keeps them, and "Keep me signed in".
 */
final readonly class SignedInDevices
{
    private const array DATA_SETS = ['site.sessions', 'auth.remember'];

    public function __construct(private PersonalDataInventory $inventory)
    {
    }

    public function signOut(UserRef $user): void
    {
        foreach (self::DATA_SETS as $key) {
            $this->inventory->provider($key)?->erase($user);
        }
    }
}
