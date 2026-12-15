<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use SightPress\Core\Infrastructure\Clock\SystemClock;
use Symfony\Component\RateLimiter\LimiterInterface;

/**
 * Named rate limits. `write` caps state-changing requests per client; `sign_in` caps sign-in attempts per account and
 * client, `sign_in_account` per account from any client (so a botnet can't multiply them) and `sign_in_client` per
 * client for any account (so one client can't try many accounts, while an office behind one address still can sign
 * in); `contact_form` caps contact form messages per client; `registration` caps sign-up forms per client; `search`
 * caps site searches per client; `assistant` caps AI assistant requests per person. The verification limits cap
 * six-digit codes: `verification_target` how many codes one address gets, `verification_client` how many codes one
 * client asks for, `verification_check` how many codes one client tries and `verification_check_target` how many are
 * tried for one address from any client. Modules ask for a limiter by policy and key, for example the client's
 * address ({@see \SightPress\Core\Http\Proxy\ClientAddress::forLimits()}) or an email.
 *
 * Counts live in the {@see RateLimitStore} that follows `cache.store` (ADR-0102): each site's database or Redis, so
 * every server shares them, or this server's files.
 */
final class RateLimiters
{
    /** @var array<string, array{policy: string, limit: positive-int, interval: string}> */
    public const array POLICIES = [
        'write' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 minute'],
        'upload_part' => ['policy' => 'sliding_window', 'limit' => 600, 'interval' => '1 minute'],
        'sign_in' => ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '15 minutes'],
        'sign_in_account' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '15 minutes'],
        'sign_in_client' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '15 minutes'],
        'verification_target' => ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '1 hour'],
        'verification_client' => ['policy' => 'sliding_window', 'limit' => 20, 'interval' => '1 hour'],
        'verification_check' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '15 minutes'],
        'verification_check_target' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 hour'],
        'contact_form' => ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '10 minutes'],
        'registration' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 hour'],
        'search' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '1 minute'],
        'assistant' => ['policy' => 'sliding_window', 'limit' => 20, 'interval' => '10 minutes'],
    ];

    /**
     * The text message limits (N-2) from the tenant's `sms.limits`: codes or messages per number, client address,
     * account and site each hour, and number lookups per site each day.
     *
     * @param array{per_number: positive-int, per_client: positive-int, per_account: positive-int, per_site: positive-int, lookups_per_day: positive-int} $limits
     *
     * @return array<string, array{policy: string, limit: positive-int, interval: string}>
     */
    public static function smsPolicies(array $limits): array
    {
        return [
            'sms_number' => ['policy' => 'sliding_window', 'limit' => $limits['per_number'], 'interval' => '1 hour'],
            'sms_client' => ['policy' => 'sliding_window', 'limit' => $limits['per_client'], 'interval' => '1 hour'],
            'sms_account' => ['policy' => 'sliding_window', 'limit' => $limits['per_account'], 'interval' => '1 hour'],
            'sms_site' => ['policy' => 'sliding_window', 'limit' => $limits['per_site'], 'interval' => '1 hour'],
            'sms_lookup' => ['policy' => 'sliding_window', 'limit' => $limits['lookups_per_day'], 'interval' => '1 day'],
        ];
    }

    private readonly string $keySecret;

    /**
     * @param string $secret `APP_SECRET`, or the key {@see RateLimitStores::secret()} keeps without one: keys (an email
     *                       address and client address, an account id) are kept only as a keyed hash made with it, so
     *                       the store holds no one's address (GD-1); never empty
     * @param array<string, array{policy: string, limit: positive-int, interval: string}> $policies
     */
    public function __construct(
        private readonly RateLimitStore $store,
        #[\SensitiveParameter] string $secret,
        private readonly array $policies = self::POLICIES,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        if ($secret === '') {
            // No fixed fallback: a key anyone could know would let them reverse the hashes (H-1.2).
            throw new InvalidArgumentException('Rate limits need a key: set APP_SECRET.');
        }
        $this->keySecret = hash_hkdf('sha256', $secret, 32, 'sightpress rate limits');
    }

    public function limiter(string $policy, string $key): LimiterInterface
    {
        $config = $this->policies[$policy] ?? throw new InvalidArgumentException(sprintf(
            'There is no rate limit policy "%s".',
            $policy,
        ));
        if (!in_array($config['policy'], ['sliding_window', 'fixed_window'], true)) {
            throw new InvalidArgumentException(sprintf('The rate limit policy "%s" must be a sliding_window or fixed_window.', $policy));
        }
        $interval = new DateTimeImmutable('@0')->modify('+' . $config['interval'])->getTimestamp();
        if ($interval < 1) {
            throw new InvalidArgumentException(sprintf('The rate limit policy "%s" has no interval.', $policy));
        }

        return new WindowLimiter($this->store, $policy . '.' . self::hashedKey($key, $this->keySecret), $config['limit'], $interval, $config['policy'] === 'sliding_window', $this->clock);
    }

    /**
     * Removes counts whose time is up (daily, {@see \SightPress\Core\Cache\PruneCacheJob}). Returns how many.
     */
    public function prune(): int
    {
        return $this->store->prune($this->clock->now()->getTimestamp());
    }

    /**
     * Where the counts are kept, for `system:check`.
     */
    public function describe(): string
    {
        return $this->store->describe();
    }

    /**
     * What the cache keeps in place of a key: a keyed hash, the same every time for the same key.
     */
    public static function hashedKey(string $key, string $secret): string
    {
        return hash_hmac('sha256', $key, $secret);
    }

    /**
     * Seconds from now (by the limiters' clock) until a limiter's retry time, at least 1.
     *
     * @return positive-int
     */
    public function secondsUntil(\DateTimeImmutable $retryAfter): int
    {
        return max(1, $retryAfter->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
