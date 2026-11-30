<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Csrf;

use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * Signed tokens for forms anyone may send without an account (the contact form), so showing one starts no session and
 * sets no cookie (GD-6, D49). A token is an HMAC over the site, the form and when it was made, with a key derived from
 * `APP_SECRET`: it can't be moved to another site or form, and it works for {@see LIFETIME}, long enough that nobody
 * has to hurry (WCAG 2.2.1). It isn't bound to a visitor; {@see CsrfMiddleware} also checks where the form was sent
 * from. Without a secret no token is valid.
 */
final readonly class FormTokens
{
    public const string FIELD = 'form_token';

    /** A little over a day. */
    public const int LIFETIME = 90_000;

    /** Times are rounded down to a quarter of an hour, so a page keeps the same token (and ETag) for a while. */
    private const int ROUND_TO = 900;

    /** How far the clocks of two web servers may be apart. */
    private const int CLOCK_SKEW = 300;

    public function __construct(
        #[SensitiveParameter] private ?string $secret,
        private ClockInterface $clock,
    ) {
    }

    public function issue(string $site, string $form): string
    {
        $now = $this->clock->now()->getTimestamp();
        $made = $now - $now % self::ROUND_TO;

        return $made . '.' . $this->signature($site, $form, $made);
    }

    public function verifies(string $site, string $form, string $token): bool
    {
        if ($this->secret === null || preg_match('/^(\d{1,12})\.([A-Za-z0-9_-]{43})$/D', $token, $match) !== 1) {
            return false;
        }
        $made = (int) $match[1];
        $age = $this->clock->now()->getTimestamp() - $made;

        return hash_equals($this->signature($site, $form, $made), $match[2])
            && $age >= -self::CLOCK_SKEW
            && $age <= self::LIFETIME;
    }

    private function signature(string $site, string $form, int $made): string
    {
        $key = hash_hkdf('sha256', $this->secret ?? 'sightpress', 32, 'sightpress public forms', $site);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', implode("\n", [$site, $form, $made]), $key, true)), '+/', '-_'), '=');
    }
}
