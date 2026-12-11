<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

use Closure;
use Redis;

/**
 * Counts in Redis (`cache.store` = `redis`), shared by every server: a hit is `INCRBY` on the window's key, which Redis
 * applies one at a time, with the key expiring by itself once it can't count any more.
 */
final class RedisRateLimitStore implements RateLimitStore
{
    private ?Redis $redis = null;

    /**
     * @param Closure(): Redis $connect connects to the server, once per request
     * @param string           $prefix  the site's part of every key
     */
    public function __construct(private readonly Closure $connect, private readonly string $prefix, private readonly string $address = 'Redis')
    {
    }

    public function hit(string $key, int $window, int $tokens, int $ttl): array
    {
        $redis = $this->redis ??= ($this->connect)();
        $current = $this->prefix . $key . ':' . $window;
        $redis->multi();
        $redis->incrBy($current, $tokens);
        $redis->expire($current, $ttl);
        $redis->get($this->prefix . $key . ':' . ($window - 1));
        $result = $redis->exec();
        if (!is_array($result)) {
            throw new \RuntimeException('Redis did not count the rate limit hit.');
        }

        return [max(0, is_numeric($result[0] ?? null) ? (int) $result[0] : 0), max(0, is_numeric($result[2] ?? null) ? (int) $result[2] : 0)];
    }

    public function reset(string $key, int $window): void
    {
        $redis = $this->redis ??= ($this->connect)();
        $redis->del([$this->prefix . $key . ':' . $window, $this->prefix . $key . ':' . ($window - 1)]);
    }

    public function prune(int $now): int
    {
        return 0;
    }

    public function describe(): string
    {
        return sprintf('in Redis at %s, shared by every server', $this->address);
    }
}
