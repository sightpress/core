<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use Psr\Clock\ClockInterface;
use SightPress\Core\Auth\Contract\DeactivatedSignIn;
use SightPress\Core\Template\Message;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Module\Event\AccountChanged;

/**
 * Keeps an account that was going to be deleted when its owner signs in during the grace period, and when an admin
 * reactivates it.
 */
final readonly class CancelErasure
{
    public function __construct(
        private Erasures $erasures,
        private Accounts $accounts,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DeactivatedSignIn|AccountChanged $event): void
    {
        if ($event instanceof DeactivatedSignIn) {
            // An account an admin had deactivated before stays deactivated, and its deletion goes on.
            if ($this->erasures->waiting($event->userId)?->wasActive === true && $this->erasures->cancel($event->userId, $event->userId, $this->clock->now())) {
                $event->allow(new Message('Welcome back. Your account won’t be deleted.'));
            }
        } elseif ($event->fields === ['status'] && $this->accounts->findAccount($event->userId)?->isActive() === true) {
            $this->erasures->cancel($event->userId, $event->changedBy, $this->clock->now(), false);
        }
    }
}
