<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

/**
 * Counts in files in the cache folder (`cache.store` = `files`): one small file per key, changed under an exclusive
 * lock, so requests at the same time on this server never lose a hit. Only this server sees them.
 */
final readonly class FileRateLimitStore implements RateLimitStore
{
    public function __construct(private string $directory)
    {
    }

    public function hit(string $key, int $window, int $tokens, int $ttl): array
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0o775, true);
        }
        $handle = fopen($this->path($key), 'c+');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('The rate limit folder %s can\'t be written to.', $this->directory));
        }
        try {
            flock($handle, LOCK_EX);
            $stored = json_decode((string) stream_get_contents($handle), true);
            $counts = is_array($stored) ? $stored : [];
            $current = max(0, self::count($counts, $window) + $tokens);
            $previous = self::count($counts, $window - 1);
            $data = json_encode(['expires' => time() + $ttl, (string) $window => $current, (string) ($window - 1) => $previous], JSON_THROW_ON_ERROR);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $data);
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return [$current, $previous];
    }

    public function reset(string $key, int $window): void
    {
        $path = $this->path($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function prune(int $now): int
    {
        $removed = 0;
        $paths = glob($this->directory . '/*.json');
        foreach ($paths === false ? [] : $paths as $path) {
            $data = json_decode((string) @file_get_contents($path), true);
            $expires = is_array($data) ? ($data['expires'] ?? 0) : 0;
            if ((!is_int($expires) || $expires < $now) && @unlink($path)) {
                ++$removed;
            }
        }

        return $removed;
    }

    public function describe(): string
    {
        return sprintf('in files in %s, which works on one server only', $this->directory);
    }

    /**
     * @param array<mixed> $counts
     *
     * @return int<0, max>
     */
    private static function count(array $counts, int $window): int
    {
        $count = $counts[(string) $window] ?? 0;

        return is_int($count) ? max(0, $count) : 0;
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }
}
