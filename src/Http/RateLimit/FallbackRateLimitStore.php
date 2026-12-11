<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A shared store with this server's files behind it: when the database or Redis can't count a hit, the limit still
 * holds on this server, and the reason is logged once per request. A limit is never skipped.
 */
final class FallbackRateLimitStore implements RateLimitStore
{
    private bool $failed = false;

    public function __construct(
        private readonly RateLimitStore $shared,
        private readonly RateLimitStore $local,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function hit(string $key, int $window, int $tokens, int $ttl): array
    {
        if (!$this->failed) {
            try {
                return $this->shared->hit($key, $window, $tokens, $ttl);
            } catch (Throwable $exception) {
                $this->fail($exception);
            }
        }

        return $this->local->hit($key, $window, $tokens, $ttl);
    }

    public function reset(string $key, int $window): void
    {
        if (!$this->failed) {
            try {
                $this->shared->reset($key, $window);
            } catch (Throwable $exception) {
                $this->fail($exception);
            }
        }
        $this->local->reset($key, $window);
    }

    public function prune(int $now): int
    {
        return $this->shared->prune($now) + $this->local->prune($now);
    }

    public function describe(): string
    {
        return $this->shared->describe();
    }

    private function fail(Throwable $exception): void
    {
        $this->failed = true;
        $this->logger->error('Rate limits are counted on this server only for now, because {store} failed: {message}', [
            'store' => $this->shared->describe(),
            'message' => $exception->getMessage(),
        ]);
    }
}
