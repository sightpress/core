<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

/**
 * Where rate limits count (ADR-0102): hits per key and time window, added up in one step, so two requests at the same
 * moment, or on two servers, never both read the old count. {@see RateLimitStores} picks the store that follows
 * `cache.store`.
 */
interface RateLimitStore
{
    /**
     * Adds `$tokens` (negative to give them back) to the key's count in the window and returns the count in this
     * window and in the one before, after adding.
     *
     * @param int<1, max> $ttl seconds the count must be kept for at least
     *
     * @return array{int<0, max>, int<0, max>}
     */
    public function hit(string $key, int $window, int $tokens, int $ttl): array;

    /**
     * Forgets the key's counts in the window and the one before.
     */
    public function reset(string $key, int $window): void;

    /**
     * Removes counts whose time is up (from the daily schedule). Returns how many.
     */
    public function prune(int $now): int;

    /**
     * Where the counts are kept, in plain words, for `system:check`.
     */
    public function describe(): string;
}
