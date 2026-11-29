<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Contract;

use SightPress\Core\User\Contract\AccountPhones;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Module\Privacy\UserRef;
use SightPress\Module\Sms\PhoneNumber;

/**
 * The {@see UserRef} the privacy tools pass to every provider: the account id, its email address and its mobile
 * number (GD-3, GD-4).
 */
final readonly class PersonRefs
{
    public function __construct(
        private Accounts $accounts,
        private AccountPhones $phones,
    ) {
    }

    public function of(int $userId): ?UserRef
    {
        $account = $this->accounts->findAccount($userId);
        if ($account === null) {
            return null;
        }
        $phone = $this->phones->phoneOf($userId)?->e164;

        return new UserRef($userId, $account->email(), $phone === null ? null : new PhoneNumber($phone));
    }
}
