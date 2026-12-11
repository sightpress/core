<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Proxy;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Remembers, in a small file in the cache folder, the last time a request with forwarding headers came from a
 * private or local address that isn't a trusted proxy: most likely a load balancer or CDN the tenant forgot to list.
 * `system:check` reads it ({@see TrustedProxyReport}). Written at most once every ten minutes, so it costs nothing on
 * a busy site.
 */
final readonly class ProxyHints
{
    public const string FILE = 'untrusted-proxy.json';

    /** Seconds between two writes of the file. */
    public const int EVERY = 600;

    public function __construct(private string $cacheDir, private ClockInterface $clock)
    {
    }

    public function saw(string $address): void
    {
        $path = $this->path();
        $now = $this->clock->now()->getTimestamp();
        $last = $this->latest();
        if ($last !== null && $last['address'] === $address && $now - $last['seen_at']->getTimestamp() < self::EVERY) {
            return;
        }
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0o775, true);
        }
        @file_put_contents($path, json_encode(['address' => $address, 'seen_at' => $now], JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /**
     * @return array{address: string, seen_at: DateTimeImmutable}|null
     */
    public function latest(): ?array
    {
        $path = $this->path();
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($data) || !is_string($data['address'] ?? null) || !is_int($data['seen_at'] ?? null)) {
            return null;
        }

        return ['address' => $data['address'], 'seen_at' => new DateTimeImmutable('@' . $data['seen_at'])];
    }

    private function path(): string
    {
        return $this->cacheDir . '/' . self::FILE;
    }
}
