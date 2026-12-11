<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\Exception\ReserveNotSupportedException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\Reservation;

/**
 * One rate limit for one key, counted in a {@see RateLimitStore} (ADR-0102). A fixed window counts the hits of the
 * current interval; a sliding window adds the share of the last interval's hits that still falls inside the interval
 * up to now, as Symfony's sliding window does. Each hit is added before it is checked, in one step, so requests at the
 * same moment or on other servers can't slip past the limit; a refused hit is given back.
 */
final readonly class WindowLimiter implements LimiterInterface
{
    /**
     * @param positive-int $limit
     * @param positive-int $interval seconds
     */
    public function __construct(
        private RateLimitStore $store,
        private string $key,
        private int $limit,
        private int $interval,
        private bool $sliding,
        private ClockInterface $clock,
    ) {
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        throw new ReserveNotSupportedException(self::class);
    }

    public function consume(int $tokens = 1): RateLimit
    {
        $now = $this->clock->now()->getTimestamp();
        $window = intdiv($now, $this->interval);
        $start = $window * $this->interval;
        $share = $this->sliding ? 1 - ($now - $start) / $this->interval : 0.0;
        [$current, $previous] = $this->store->hit($this->key, $window, $tokens, 2 * $this->interval);
        $used = $current + (int) floor($previous * $share);
        if ($tokens > 0 && $used > $this->limit) {
            $this->store->hit($this->key, $window, -$tokens, 2 * $this->interval);
            $current = max(0, $current - $tokens);

            return new RateLimit(max(0, $this->limit - ($used - $tokens)), $this->retryAt($now, $start, $current, $previous, $tokens), false, $this->limit);
        }

        return new RateLimit(max(0, $this->limit - $used), $used < $this->limit ? self::at($now) : $this->retryAt($now, $start, $current, $previous, 1), true, $this->limit);
    }

    public function reset(): void
    {
        $this->store->reset($this->key, intdiv($this->clock->now()->getTimestamp(), $this->interval));
    }

    /**
     * When `$tokens` more would fit: later in this window, once enough of the last window's hits have slid out, or in
     * the next one, once enough of this window's have.
     */
    private function retryAt(int $now, int $start, int $current, int $previous, int $tokens): DateTimeImmutable
    {
        $end = $start + $this->interval;
        if (!$this->sliding || $tokens > $this->limit) {
            return self::at($end);
        }
        $room = $this->limit - $tokens - $current;
        if ($room >= 0 && $previous > 0) {
            return self::at(max($now, $start + (int) floor($this->interval * (1 - ($room + 1) / $previous)) + 1));
        }

        return self::at($end + (int) floor($this->interval * max(0, 1 - ($this->limit - $tokens + 1) / max(1, $current))) + 1);
    }

    private static function at(int $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $timestamp);
    }
}
