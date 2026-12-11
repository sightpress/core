<?php

declare(strict_types=1);

namespace SightPress\Core\Auth;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Auth\Contract\DeactivatedSignIn;
use SightPress\Core\Template\Message;
use SightPress\Core\Http\Proxy\ClientAddress;
use SightPress\Core\Http\RateLimit\RateLimiters;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\Account;
use SightPress\Core\User\Contract\Accounts;
use Symfony\Component\RateLimiter\LimiterInterface;

/**
 * Checks an email address and password, and starts and ends signed-in sessions.
 *
 * Attempts are limited per account and client address (`sign_in` rate limit: 5 in 15 minutes), per account from any
 * client (`sign_in_account`: 10) and per client for any account (`sign_in_client`: 30). A wrong
 * address, a wrong password and an account that can't sign in all give the same answer, after the same work. Only
 * with the right password does someone learn that an account they made themselves still waits for its email
 * address to be confirmed.
 */
final readonly class SignIn
{
    public const string SESSION_USER = \SightPress\Core\Http\Session\Session::USER_ID;
    public const string SESSION_SITE = 'auth.site_id';
    public const string SESSION_STAMP = 'auth.password_stamp';

    public function __construct(
        private SignInIdentifier $identifiers,
        private Accounts $accounts,
        private PasswordHasher $hasher,
        private RateLimiters $limiters,
        private ClockInterface $clock,
        private Site $site,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * Signs in with an email address or, while text messages are on, a confirmed mobile number (N-5). Wrong tries are
     * counted per account when the identifier names one, so switching between the email address and the number
     * doesn't start the count again; otherwise per identifier.
     */
    public function attempt(ServerRequestInterface $request, #[SensitiveParameter] string $identifier, #[SensitiveParameter] string $password): SignInResult
    {
        $account = $this->identifiers->account($identifier);
        $limiter = $this->limiter($request, $account === null ? 'id:' . $this->identifiers->normalise($identifier) : 'account:' . $account->id());
        if ($limiter instanceof SignInResult) {
            return $limiter;
        }

        $hash = $account?->passwordHash();
        if (!$this->hasher->verify($password, $hash) || $account === null || $hash === null) {
            return SignInResult::wrongCredentials();
        }
        if ($account->awaitsEmailVerification()) {
            $limiter->reset();

            return SignInResult::unconfirmed($account);
        }
        $notice = null;
        if (!$account->isActive()) {
            $notice = $this->reactivated($account);
            if ($notice === null) {
                return SignInResult::wrongCredentials();
            }
        }

        $limiter->reset();
        if ($this->hasher->needsRehash($hash)) {
            $account->setPasswordHash($this->hasher->hash($password), $this->clock->now());
            $this->accounts->saveAccount($account);
        }

        return SignInResult::signedIn($account, $notice);
    }

    /**
     * Lets a listener make the account able to sign in again (someone whose account was going to be deleted, GD-4).
     */
    private function reactivated(Account $account): ?Message
    {
        $event = new DeactivatedSignIn((int) $account->id());
        $this->events->dispatch($event);

        return $account->isActive() ? $event->notice() : null;
    }

    /**
     * Checks the password of someone already signed in, before they change their password or email address. Wrong
     * tries count towards the same `sign_in` limit as signing in, so it can't be used to guess passwords faster.
     */
    public function confirmPassword(ServerRequestInterface $request, Account $account, #[SensitiveParameter] string $password): SignInResult
    {
        $limiter = $this->limiter($request, 'account:' . $account->id());
        if ($limiter instanceof SignInResult) {
            return $limiter;
        }
        if (!$this->hasher->verify($password, $account->passwordHash())) {
            return SignInResult::wrongCredentials();
        }
        $limiter->reset();

        return SignInResult::signedIn($account);
    }

    /**
     * Signs the account in for this session; the session gets a new id, so an old one can't be reused. The session
     * remembers a stamp of the password, so changing the password signs out every other session.
     */
    public function start(ServerRequestInterface $request, Account $account): void
    {
        $session = Session::fromRequest($request);
        $session->regenerate();
        $session->set(self::SESSION_USER, $account->id());
        $session->set(self::SESSION_SITE, $this->site->id);
        $session->set(self::SESSION_STAMP, self::stamp($account));
    }

    /**
     * Whether the session was signed in with the account's current password.
     */
    public function isCurrent(ServerRequestInterface $request, Account $account): bool
    {
        $stamp = Session::fromRequest($request)->get(self::SESSION_STAMP);

        return is_string($stamp) && hash_equals(self::stamp($account), $stamp);
    }

    /**
     * Signs out: the session is emptied and gets a new id.
     */
    public function end(ServerRequestInterface $request): void
    {
        Session::fromRequest($request)->invalidate();
    }

    /**
     * The id of the user signed in to this site in the request's session, or null.
     */
    public function userId(ServerRequestInterface $request): ?int
    {
        $session = Session::fromRequest($request);
        $user = $session->get(self::SESSION_USER);

        return $session->get(self::SESSION_SITE) === $this->site->id && is_int($user) ? $user : null;
    }

    /**
     * Counts a try against every sign-in limit (ADR-0102): the client's for any account (`sign_in_client`), the
     * account's from any client (`sign_in_account`) and the two together (`sign_in`), in that order, stopping at the
     * first that refuses. Returns the limiter of the account and client together, which a right password resets, or
     * the answer when a limit refused.
     */
    private function limiter(ServerRequestInterface $request, string $key): LimiterInterface|SignInResult
    {
        $client = ClientAddress::forLimits($request);
        $pair = $this->limiters->limiter('sign_in', $key . '|' . $client);
        foreach ([$this->limiters->limiter('sign_in_client', $client), $this->limiters->limiter('sign_in_account', $key), $pair] as $limiter) {
            $limit = $limiter->consume();
            if (!$limit->isAccepted()) {
                return SignInResult::throttled($this->limiters->secondsUntil($limit->getRetryAfter()));
            }
        }

        return $pair;
    }

    private static function stamp(Account $account): string
    {
        return substr(hash('sha256', 'sightpress session ' . ($account->passwordHash() ?? '')), 0, 32);
    }
}
