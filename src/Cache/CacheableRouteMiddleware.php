<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Module\Cache\CacheTags;

/**
 * Put in front of every route that says `cacheable: true` ({@see \SightPress\Core\Http\RouteInstaller}): it tells the
 * page cache the response may be kept, and tags it with the module that rendered it (`module:<id>`), so turning the
 * module off, or purging its tag, drops it.
 */
final readonly class CacheableRouteMiddleware implements MiddlewareInterface
{
    public function __construct(private string $module)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $state = PageCacheRequest::fromRequest($request);
        if ($state !== null) {
            $state->markCacheable();
            $state->tags->add(CacheTags::module($this->module));
        }

        return $handler->handle($request);
    }
}
