<?php

declare(strict_types=1);

namespace SightPress\Core\User\Contract;

/**
 * Every account of the site, for the people who manage them (erased ones aren't listed): listing, deactivating and reactivating. A deactivated
 * person can't sign in (open sessions end on their next request); their content stays. Each change dispatches
 * {@see AccountChanged} with the field `status`.
 */
interface AccountRoster
{
    /** Erased accounts keep an address at this domain (`erased-12@former-user.invalid`) and aren't listed. */
    public const string FORMER_USER_DOMAIN = 'former-user.invalid';

    /**
     * Some accounts, for a screenful of a list; erased ones and ids without an account are left out.
     *
     * @param list<int> $ids
     *
     * @return array<int, AccountSummary> by id, ordered by id
     */
    public function summariesOf(array $ids): array;

    public function summary(int $id): ?AccountSummary;

    /**
     * @throws AccountException when there is no such account
     */
    public function deactivate(int $id, ?int $changedBy): void;

    /**
     * @throws AccountException when there is no such account
     */
    public function reactivate(int $id, ?int $changedBy): void;

    /**
     * Reads the account from the database again, after it was changed there (erased, GD-4).
     */
    public function reload(int $id): void;
}
