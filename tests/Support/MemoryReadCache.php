<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Module\Cache\ReadCache;

/**
 * A read cache in memory, for unit tests of services that read through one.
 */
final class MemoryReadCache implements ReadCache
{
    /** @var array<string, mixed> */
    private array $entries = [];

    public int $computed = 0;

    public function get(string $module, string $key, callable $compute, array $tags = [], ?int $ttl = null): mixed
    {
        if (!array_key_exists($module . '|' . $key, $this->entries)) {
            ++$this->computed;
            $this->entries[$module . '|' . $key] = $compute();
        }

        return $this->entries[$module . '|' . $key];
    }

    public function delete(string $module, string ...$keys): void
    {
        foreach ($keys as $key) {
            unset($this->entries[$module . '|' . $key]);
        }
    }

    public function clear(string $module): void
    {
        $this->entries = array_filter($this->entries, static fn (string $id): bool => !str_starts_with($id, $module . '|'), ARRAY_FILTER_USE_KEY);
    }
}
