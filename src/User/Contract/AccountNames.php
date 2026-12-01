<?php

declare(strict_types=1);

namespace SightPress\Core\User\Contract;

/**
 * The names of an account, to greet its owner with. Nothing for an erased account.
 */
interface AccountNames
{
    /**
     * @return array{first: string, display: string}|null
     */
    public function namesOf(int $userId): ?array;
}
