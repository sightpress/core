<?php

declare(strict_types=1);

namespace SightPress\Core\Auth\Contract;

use SightPress\Core\Template\Message;

/**
 * Someone typed the right password of an account that can't sign in (GD-4). A listener that made it able to sign in
 * again says so with {@see allow()}; otherwise they get the same answer as for a wrong password.
 */
final class DeactivatedSignIn
{
    private ?Message $notice = null;

    public function __construct(public readonly int $userId)
    {
    }

    /**
     * @param Message $notice shown on the next page
     */
    public function allow(Message $notice): void
    {
        $this->notice = $notice;
    }

    public function notice(): ?Message
    {
        return $this->notice;
    }
}
