<?php

declare(strict_types=1);

namespace SightPress\Core\User;

use SightPress\Core\Infrastructure\Privacy\ConsentChanged;
use SightPress\Core\Infrastructure\Sms\TextConsent;

/**
 * Keeps the account's copy of the consent to text messages, which decides whether texts are sent, in step with a
 * consent withdrawn on *Your data* or changed by a module (GD-7).
 */
final readonly class FollowTextConsent
{
    public function __construct(private UserRepository $users)
    {
    }

    public function __invoke(ConsentChanged $event): void
    {
        if ($event->purpose === TextConsent::PURPOSE) {
            $this->users->followTextConsent($event->userId, $event->given);
        }
    }
}
