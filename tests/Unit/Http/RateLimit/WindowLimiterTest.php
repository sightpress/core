<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\RateLimit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\RateLimit\WindowLimiter;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\MemoryRateLimitStore;
use Symfony\Component\RateLimiter\Exception\ReserveNotSupportedException;

#[CoversClass(WindowLimiter::class)]
final class WindowLimiterTest extends TestCase
{
    public function testAFixedWindowCountsUntilItEnds(): void
    {
        $clock = new FixedClock(new DateTimeImmutable('@6000'));
        $store = new MemoryRateLimitStore();
        $limiter = new WindowLimiter($store, 'k', 3, 60, false, $clock);
        foreach ([2, 1, 0] as $left) {
            $limit = $limiter->consume();
            self::assertTrue($limit->isAccepted());
            self::assertSame($left, $limit->getRemainingTokens());
        }
        self::assertSame(6060, $limiter->consume()->getRetryAfter()->getTimestamp(), 'the third used it up: wait for the next window');
        $refused = $limiter->consume();
        self::assertFalse($refused->isAccepted());
        self::assertSame(6060, $refused->getRetryAfter()->getTimestamp());
        self::assertSame(3, $store->counts['k'][100], 'a refused hit is given back');

        $clock->advance(60);
        self::assertTrue($limiter->consume()->isAccepted(), 'a fixed window forgets the last one');
        self::assertFalse($limiter->consume(4)->isAccepted());
        self::assertSame(6120, $limiter->consume(4)->getRetryAfter()->getTimestamp(), 'more than the limit: never in this window');
    }

    public function testASlidingWindowStillCountsTheShareOfTheLastOne(): void
    {
        $clock = new FixedClock(new DateTimeImmutable('@6000'));
        $store = new MemoryRateLimitStore();
        $limiter = new WindowLimiter($store, 'k', 4, 60, true, $clock);
        for ($i = 0; $i < 4; ++$i) {
            self::assertTrue($limiter->consume()->isAccepted());
        }
        $clock->advance(75); // 6075: the last window still counts 3 of its 4
        self::assertTrue($limiter->consume()->isAccepted());
        $refused = $limiter->consume();
        self::assertFalse($refused->isAccepted());
        // floor(4 * (1 - f)) must drop to 2 (5 hits less this one): f > 0.25, from 6076.
        self::assertSame(6076, $refused->getRetryAfter()->getTimestamp());

        $clock->advance(15); // 6090: 2 of the last window, 1 in this one
        self::assertTrue($limiter->consume()->isAccepted());
        self::assertFalse($limiter->consume()->isAccepted());
        $clock->advance(29); // 6119: the last window's share is 0, this one holds 2
        self::assertTrue($limiter->consume()->isAccepted());
        self::assertTrue($limiter->consume()->isAccepted());
        $full = $limiter->consume();
        self::assertFalse($full->isAccepted());
        // This window is full (4): in the next one floor(4 * (1 - f)) must drop to 3, so f > 0, from 6121.
        self::assertSame(6121, $full->getRetryAfter()->getTimestamp());
    }

    public function testResetForgetsTheCountsAndReserveIsNotOffered(): void
    {
        $store = new MemoryRateLimitStore();
        $limiter = new WindowLimiter($store, 'k', 1, 60, true, new FixedClock());
        $limiter->consume();
        self::assertFalse($limiter->consume()->isAccepted());
        $limiter->reset();
        self::assertTrue($limiter->consume()->isAccepted());

        $this->expectException(ReserveNotSupportedException::class);
        $limiter->reserve();
    }
}
