<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

/**
 * A response kept in the page cache: its status, headers and body, with a marker where the request's CSP nonce was
 * (every hit gets a fresh nonce), and an `ETag` of that body, the same for every hit.
 */
final readonly class CachedPage
{
    /** Stands where the nonce of the request that filled the cache was, in the body and the headers. */
    public const string NONCE = '{{sightpress-csp-nonce}}';

    /**
     * @param array<string, list<string>> $headers
     * @param list<string>                $tags
     * @param array<string, mixed>        $answered what the request was about, for analytics on a hit (H-2.2)
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public array $tags = [],
        public array $answered = [],
    ) {
    }

    /**
     * The `ETag` of the stored body: the same on every hit, whatever nonce each one gets.
     */
    public function etag(): string
    {
        return '"' . hash('xxh128', $this->status . "\n" . implode("\n", $this->headers['Content-Type'] ?? []) . "\n" . $this->body) . '"';
    }

    /**
     * @return array{status: int, headers: array<string, list<string>>, body: string, tags: list<string>, answered: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'headers' => $this->headers, 'body' => $this->body, 'tags' => $this->tags, 'answered' => $this->answered];
    }

    /**
     * A page read back from the store, or null for anything else (an entry of an older shape is simply a miss).
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value) || !is_int($value['status'] ?? null) || !is_array($value['headers'] ?? null) || !is_string($value['body'] ?? null)) {
            return null;
        }
        $headers = [];
        foreach ($value['headers'] as $name => $values) {
            if (is_string($name) && is_array($values)) {
                $headers[$name] = array_values(array_filter($values, is_string(...)));
            }
        }
        $tags = is_array($value['tags'] ?? null) ? array_values(array_filter($value['tags'], is_string(...))) : [];
        $answered = is_array($value['answered'] ?? null) ? $value['answered'] : [];

        /** @var array<string, mixed> $answered */
        return new self($value['status'], $headers, $value['body'], $tags, $answered);
    }
}
