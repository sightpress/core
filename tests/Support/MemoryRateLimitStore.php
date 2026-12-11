<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Core\Http\RateLimit\RateLimitStore;

/**
 * Rate limit counts in memory, for unit tests.
 */
final class MemoryRateLimitStore implements RateLimitStore
{
    /** @var array<string, array<int, int>> */
    public array $counts = [];

    public function hit(string $key, int $window, int $tokens, int $ttl): array
    {
        $this->counts[$key][$window] = max(0, ($this->counts[$key][$window] ?? 0) + $tokens);

        return [$this->counts[$key][$window], max(0, $this->counts[$key][$window - 1] ?? 0)];
    }

    public function reset(string $key, int $window): void
    {
        unset($this->counts[$key]);
    }

    /**
     * Removes every count: in tests, whatever is kept counts as expired once pruning runs.
     */
    public function prune(int $now): int
    {
        $removed = count($this->counts);
        $this->counts = [];

        return $removed;
    }

    public function describe(): string
    {
        return 'in memory';
    }
}
