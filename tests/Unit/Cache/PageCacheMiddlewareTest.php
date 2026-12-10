<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Monolog\Logger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Cache\CachedPage;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\PageCache;
use SightPress\Core\Cache\PageCacheMiddleware;
use SightPress\Core\Cache\PageCacheRequest;
use SightPress\Core\Http\AcceptNegotiator;
use SightPress\Core\Http\AfterResponse;
use SightPress\Core\Http\Contract\AnsweredResource;
use SightPress\Core\Http\Contract\RequestAnswered;
use SightPress\Core\Http\Error\ErrorCatalogue;
use SightPress\Core\Http\Error\ErrorResponder;
use SightPress\Core\Http\Error\HtmlErrorRenderer;
use SightPress\Core\Http\Error\JsonErrorRenderer;
use SightPress\Core\Http\Security\CspNonce;
use SightPress\Core\Tenant\SiteContext;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\RecordingEvents;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\Cache\CacheTags;
use Slim\Exception\HttpGoneException;
use Slim\Exception\HttpNotFoundException;

#[CoversClass(PageCacheMiddleware::class)]
#[UsesNamespace('SightPress\Core\Cache')]
#[UsesNamespace('SightPress\Core\Http')]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Infrastructure')]
final class PageCacheMiddlewareTest extends TestCase
{
    private TemporaryDirectory $directory;

    private RecordingEvents $events;

    private AfterResponse $after;

    private int $rendered = 0;

    /** @var array<string, string> */
    private array $nonces = [];

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $this->events = new RecordingEvents();
        $this->after = new AfterResponse(new Logger('test'));
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testKeepsAPublicPageAndAnswersTheNextVisitorFromItWithAFreshNonce(): void
    {
        $middleware = $this->middleware();
        $page = $this->page('<p nonce="%s">About</p>', ['Vary' => 'Accept', 'Content-Language' => 'en-GB', 'Content-Security-Policy' => "script-src 'nonce-%s'"], answered: static fn (AnsweredResource $resource) => $resource->page(3, 'en-GB'));

        $first = $middleware->process($this->request('one'), $page);
        $second = $middleware->process($this->request('two'), $page);

        self::assertSame(1, $this->rendered);
        self::assertSame('<p nonce="' . $this->nonces['one'] . '">About</p>', (string) $first->getBody());
        self::assertSame('<p nonce="' . $this->nonces['two'] . '">About</p>', (string) $second->getBody());
        self::assertSame("script-src 'nonce-" . $this->nonces['two'] . "'", $second->getHeaderLine('Content-Security-Policy'));
        self::assertSame(['en-GB', 'Accept'], [$second->getHeaderLine('Content-Language'), $second->getHeaderLine('Vary')]);
        foreach ([$first, $second] as $response) {
            self::assertSame('public, max-age=0, must-revalidate', $response->getHeaderLine('Cache-Control'));
        }
        self::assertSame($first->getHeaderLine('ETag'), $second->getHeaderLine('ETag'));

        self::assertSame([], $this->events->events, 'analytics hears about a hit after it is sent');
        $this->after->run();
        $answered = $this->told()[0] ?? null;
        self::assertInstanceOf(RequestAnswered::class, $answered);
        self::assertSame([200, 'page', 3, 'en-GB', false], [$answered->status, $answered->resource->kind(), $answered->resource->pageId(), $answered->resource->locale(), $answered->signedIn]);
    }

    public function testAHitOfAFileOrAMarkdownPageIsToldAsWhatItWas(): void
    {
        $middleware = $this->middleware();
        $sitemap = $this->page('<urlset/>', answered: static fn (AnsweredResource $resource) => $resource->file('sitemap'));
        $markdown = $this->page('# About', answered: static fn (AnsweredResource $resource) => $resource->page(3, 'pt-PT', true));
        $nothing = $this->page('plain');

        foreach ([['/sitemap.xml', $sitemap], ['/about.md', $markdown], ['/plain', $nothing]] as [$path, $handler]) {
            $middleware->process($this->request('a', $path), $handler);
            $middleware->process($this->request('b', $path), $handler);
        }
        $this->after->run();

        self::assertSame(['sitemap', 'markdown', null], array_map(static fn (object $event): ?string => $event instanceof RequestAnswered ? $event->resource->kind() : 'other', $this->told()));
    }

    public function testAMatchingETagAnswersNotModifiedFromTheCacheAndFresh(): void
    {
        $middleware = $this->middleware();
        $page = $this->page('About', ['Content-Language' => 'en-GB', 'Link' => '</about>; rel="canonical"', 'Content-Type' => 'text/html']);
        $etag = $middleware->process($this->request('a'), $page)->getHeaderLine('ETag');

        $hit = $middleware->process($this->request('b')->withHeader('If-None-Match', 'W/"x", ' . $etag), $page);
        $any = $this->middleware(new TenantCache(enabled: false))->process($this->request('c')->withHeader('If-None-Match', '*'), $page);

        foreach ([$hit, $any] as $response) {
            self::assertSame(304, $response->getStatusCode());
            self::assertSame('', (string) $response->getBody());
            self::assertSame(['en-GB', '</about>; rel="canonical"', 'public, max-age=0, must-revalidate'], [$response->getHeaderLine('Content-Language'), $response->getHeaderLine('Link'), $response->getHeaderLine('Cache-Control')]);
            self::assertFalse($response->hasHeader('Content-Type'));
        }
        self::assertSame(2, $this->rendered, 'the cache was off for the second middleware');
    }

    public function testNotFoundAndGoneFromACacheableRouteAreRenderedAndKept(): void
    {
        $middleware = $this->middleware();
        foreach ([HttpNotFoundException::class, HttpGoneException::class] as $exception) {
            $handler = new CallbackHandler(function (ServerRequestInterface $request) use ($exception): ResponseInterface {
                ++$this->rendered;
                PageCacheRequest::fromRequest($request)?->markCacheable();

                throw new $exception($request);
            });
            $path = '/missing-' . $this->rendered;
            $first = $middleware->process($this->request('a', $path), $handler);
            $second = $middleware->process($this->request('b', $path), $handler);

            self::assertSame($first->getStatusCode(), $second->getStatusCode());
            self::assertSame((string) $first->getBody(), (string) $second->getBody());
            self::assertSame('public, max-age=0, must-revalidate', $second->getHeaderLine('Cache-Control'));
        }
        self::assertSame(2, $this->rendered);
    }

    public function testNotFoundFromAnyOtherRouteIsLeftToTheErrorPages(): void
    {
        $this->expectException(HttpNotFoundException::class);

        $this->middleware()->process($this->request('a'), new CallbackHandler(static fn (ServerRequestInterface $request): ResponseInterface => throw new HttpNotFoundException($request)));
    }

    public function testNotFoundForSomeoneSignedInIsLeftToTheErrorPagesInTheirLanguage(): void
    {
        $this->expectException(HttpNotFoundException::class);

        $this->middleware()->process($this->request('a')->withCookieParams(['sightpress_session' => 'x']), new CallbackHandler(static function (ServerRequestInterface $request): ResponseInterface {
            PageCacheRequest::fromRequest($request)?->markCacheable();

            throw new HttpNotFoundException($request);
        }));
    }

    public function testKeepsNothingPersonalNorWhatVariesByVisitor(): void
    {
        $middleware = $this->middleware();
        $handlers = [
            'private' => $this->page('Hi', ['Cache-Control' => 'private, no-cache']),
            'no-store' => $this->page('Hi', ['Cache-Control' => 'no-store']),
            'a cookie' => $this->page('Hi', ['Set-Cookie' => 'a=b']),
            'a route that didn’t opt in' => $this->page('Hi', cacheable: false),
        ];
        foreach ($handlers as $why => $handler) {
            $first = $middleware->process($this->request('a', '/' . md5($why)), $handler);
            $middleware->process($this->request('b', '/' . md5($why)), $handler);
            self::assertFalse($first->hasHeader('ETag'), $why);
        }
        self::assertSame(8, $this->rendered);

        $this->rendered = 0;
        foreach (['/language' => $this->page('Hi', ['Vary' => 'Accept, Accept-Language']), '/moved' => $this->page('', status: 302)] as $path => $handler) {
            $first = $middleware->process($this->request('a', $path), $handler);
            $middleware->process($this->request('b', $path), $handler);
            self::assertSame('public, max-age=0, must-revalidate', $first->getHeaderLine('Cache-Control'), 'browsers still revalidate');
        }
        self::assertSame(4, $this->rendered, 'never kept');
    }

    /**
     * Marketing parameters share the key of the address without them (H-1.9): a request with them is answered from
     * what is kept, but never fills it, and a kept redirect is rendered again so it takes the parameters along.
     */
    public function testARequestWithMarketingParametersNeverFillsTheCache(): void
    {
        $middleware = $this->middleware();
        $moved = new CallbackHandler(function (ServerRequestInterface $request): ResponseInterface {
            ++$this->rendered;
            PageCacheRequest::fromRequest($request)?->markCacheable();

            return new Response(301, ['Location' => (string) $request->getUri()->withPath('/about'), 'Cache-Control' => 'public']);
        });
        $campaign = fn (string $label, string $path): ServerRequestInterface => ($request = $this->request($label, $path))
            ->withUri($request->getUri()->withQuery('utm_source=attacker'))
            ->withQueryParams(['utm_source' => 'attacker']);

        $middleware->process($campaign('a', '/about/'), $moved);
        $normal = $middleware->process($this->request('b', '/about/'), $moved);
        self::assertSame('https://example.org/about', $normal->getHeaderLine('Location'), 'the campaign’s redirect wasn’t kept');
        $again = $middleware->process($campaign('c', '/about/'), $moved);
        self::assertSame('https://example.org/about?utm_source=attacker', $again->getHeaderLine('Location'), 'a kept redirect is rendered again');
        self::assertSame(3, $this->rendered);

        $this->rendered = 0;
        $page = $this->page('Hi');
        $middleware->process($campaign('a', '/hours'), $page);
        $middleware->process($this->request('b', '/hours'), $page);
        $middleware->process($campaign('c', '/hours'), $page);
        self::assertSame(2, $this->rendered, 'a page kept from a request without them answers one with them');
    }

    public function testRequestsThatCanTBeCachedGoStraightThrough(): void
    {
        $middleware = $this->middleware();
        $page = $this->page('Hi');

        $middleware->process(new ServerRequest('GET', 'https://example.org/'), $page);
        $middleware->process($this->request('a')->withMethod('POST'), $page);
        $middleware->process($this->request('a')->withMethod('POST'), $page);
        $noNonce = $this->request('a')->withoutAttribute(CspNonce::class);
        $middleware->process($noNonce, $page);
        $middleware->process($noNonce, $page);

        self::assertSame(5, $this->rendered);
    }

    /**
     * @return list<object> what listeners heard so far
     */
    private function told(): array
    {
        return $this->events->events;
    }

    private function middleware(TenantCache $config = new TenantCache(store: TenantCache::FILES)): PageCacheMiddleware
    {
        $factory = new Psr17Factory();
        $cache = new PageCache(new CachePools($config, $this->directory->path, new Logger('test')), $config, new AcceptNegotiator(), version: '1');
        $errors = new ErrorResponder(new ErrorCatalogue(), new HtmlErrorRenderer(), new JsonErrorRenderer(), new AcceptNegotiator(), $factory, $factory, new Logger('test'));

        return new PageCacheMiddleware($cache, $config, $errors, $this->after, new FixedClock(), $factory);
    }

    /**
     * A visitor's request, with a nonce like the real ones (random, 24 characters) named by `$label`.
     */
    private function request(string $label, string $path = '/about'): ServerRequestInterface
    {
        $this->nonces[$label] ??= CspNonce::generate()->value;

        return new ServerRequest('GET', 'https://example.org' . $path)
            ->withAttribute(CspNonce::class, new CspNonce($this->nonces[$label]))
            ->withAttribute(SiteContext::class, new SiteContext(SiteFixture::site(), new ArrayContainer([EventDispatcherInterface::class => $this->events])));
    }

    /**
     * A handler that renders `$body` with the request's nonce wherever `%s` is, from a route that may be cached.
     *
     * @param array<string, string>               $headers
     * @param (\Closure(AnsweredResource): void)|null $answered
     */
    private function page(string $body, array $headers = [], bool $cacheable = true, int $status = 200, ?\Closure $answered = null): CallbackHandler
    {
        return new CallbackHandler(function (ServerRequestInterface $request) use ($body, $headers, $cacheable, $status, $answered): ResponseInterface {
            ++$this->rendered;
            if ($cacheable) {
                PageCacheRequest::fromRequest($request)?->markCacheable();
            }
            $resource = AnsweredResource::fromRequest($request);
            if ($answered !== null && $resource !== null) {
                $answered($resource);
            }
            CacheTags::of($request)->add('page:3');
            $attribute = $request->getAttribute(CspNonce::class);
            $nonce = $attribute instanceof CspNonce ? $attribute->value : '';
            $response = new Response($status, array_map(static fn (string $value): string => sprintf($value, $nonce), $headers) + ['Cache-Control' => 'public']);
            $response->getBody()->write(sprintf($body, $nonce));

            return $response;
        });
    }
}
