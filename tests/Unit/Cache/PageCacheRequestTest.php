<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Cache\CacheableRouteMiddleware;
use SightPress\Core\Cache\PageCacheRequest;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Module\Cache\CacheTags;

#[CoversClass(PageCacheRequest::class)]
#[CoversClass(CacheableRouteMiddleware::class)]
final class PageCacheRequestTest extends TestCase
{
    public function testACacheableRouteSaysSoAndTagsItsModule(): void
    {
        $state = new PageCacheRequest();
        $request = $state->attachTo(new ServerRequest('GET', '/events'));
        $seen = null;

        new CacheableRouteMiddleware('acme.events')->process($request, new CallbackHandler(static function (ServerRequestInterface $request) use (&$seen): Response {
            $seen = PageCacheRequest::fromRequest($request);
            CacheTags::of($request)->add('acme_event:4');

            return new Response();
        }));

        self::assertSame($state, $seen);
        self::assertTrue($state->isCacheable());
        self::assertSame(['module:acme.events', 'acme_event:4'], $state->tags->all());
    }

    public function testOtherRoutesLeaveItAndRequestsWithoutOneAreFine(): void
    {
        $state = new PageCacheRequest();
        self::assertFalse($state->isCacheable());
        self::assertNull(PageCacheRequest::fromRequest(new ServerRequest('GET', '/')));

        $response = new CacheableRouteMiddleware('page')->process(new ServerRequest('GET', '/'), new CallbackHandler(static fn (): Response => new Response(204)));

        self::assertSame(204, $response->getStatusCode());
    }
}
