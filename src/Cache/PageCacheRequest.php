<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Psr\Http\Message\ServerRequestInterface;
use SightPress\Module\Cache\CacheTags;

/**
 * What the page cache learns about a request while it is answered (H-2.1): whether its route said it may be cached
 * ({@see CacheableRouteMiddleware}), and the tags of what the response shows. {@see PageCacheMiddleware} puts one
 * on every request it may store, before routing, and reads it back once the response is ready.
 */
final class PageCacheRequest
{
    public readonly CacheTags $tags;

    private bool $cacheable = false;

    public function __construct()
    {
        $this->tags = new CacheTags();
    }

    public static function fromRequest(ServerRequestInterface $request): ?self
    {
        $state = $request->getAttribute(self::class);

        return $state instanceof self ? $state : null;
    }

    /**
     * The request with this state and its tags on it, where handlers find them ({@see CacheTags::of()}).
     */
    public function attachTo(ServerRequestInterface $request): ServerRequestInterface
    {
        return $request->withAttribute(self::class, $this)->withAttribute(CacheTags::ATTRIBUTE, $this->tags);
    }

    public function markCacheable(): void
    {
        $this->cacheable = true;
    }

    public function isCacheable(): bool
    {
        return $this->cacheable;
    }
}
