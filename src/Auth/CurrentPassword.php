<?php

declare(strict_types=1);

namespace SightPress\Core\Auth;

use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use SightPress\Core\Auth\Contract\PasswordCheck;
use SightPress\Core\Auth\Http\AuthPages;
use SightPress\Core\Auth\Http\ChangePasswordHandler;
use SightPress\Core\Template\Message;
use SightPress\Core\User\Contract\Account;

final readonly class CurrentPassword implements PasswordCheck
{
    public function __construct(private SignIn $signIn)
    {
    }

    public function problem(ServerRequestInterface $request, Account $account, #[SensitiveParameter] string $password): string|Message|null
    {
        $check = $this->signIn->confirmPassword($request, $account, $password);
        if ($check->succeeded()) {
            return null;
        }

        return $check->retryAfter !== null ? AuthPages::tooManyAttempts('typed your password', $check->retryAfter) : ChangePasswordHandler::WRONG;
    }
}
