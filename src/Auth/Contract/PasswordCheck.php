<?php

declare(strict_types=1);

namespace SightPress\Core\Auth\Contract;

use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use SightPress\Core\Template\Message;
use SightPress\Core\User\Contract\Account;

/**
 * Asks someone already signed in for their password before something important, with the same limit of tries as
 * signing in.
 */
interface PasswordCheck
{
    /**
     * What is wrong, in plain words, or null when it is their password.
     */
    public function problem(ServerRequestInterface $request, Account $account, #[SensitiveParameter] string $password): string|Message|null;
}
