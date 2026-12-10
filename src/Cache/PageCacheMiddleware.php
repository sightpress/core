<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Http\AfterResponse;
use SightPress\Core\Http\Contract\AnsweredResource;
use SightPress\Core\Http\Contract\RequestAnswered;
use SightPress\Core\Http\Error\ErrorResponder;
use SightPress\Core\Http\Security\CspNonce;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\SiteContext;
use SightPress\Core\Tenant\TenantCache;
use Slim\Exception\HttpGoneException;
use Slim\Exception\HttpNotFoundException;

/**
 * Answers public pages from the page cache, and keeps the ones it may (H-2.1, ADR-0096). It runs once the site is
 * known and before the session, routing and everything that reads the database, so a hit costs no query with the
 * `files` store (H-2.2).
 *
 * A response is kept when its route said it may be ({@see CacheableRouteMiddleware}), the request has a key
 * ({@see PageCache::keyFor()}) and no query string (marketing parameters share the key of the address without them, so
 * they must never be kept in it), and the response is `200`, `301`, `404` or `410`, says `public` (or nothing), sets no
 * cookie and varies on nothing but `Accept`. "Not found" and "gone" from a cacheable route are rendered here, as
 * the error middleware would, so they can be kept too.
 *
 * Every response of a cacheable route, kept or not, gets the browser rules of gap 6: `public, max-age=0,
 * must-revalidate` (with `s-maxage` when a CDN is in front) and an `ETag` that doesn't change with the request's CSP
 * nonce, so a matching `If-None-Match` answers `304`. A hit gets a fresh nonce, and analytics hears about it after
 * the response is sent, with what the page was (H-2.2).
 */
final readonly class PageCacheMiddleware implements MiddlewareInterface
{
    private const array KEPT_STATUSES = [200, 301, 404, 410];

    public function __construct(
        private PageCache $cache,
        private TenantCache $config,
        private ErrorResponder $errors,
        private AfterResponse $after,
        private ClockInterface $clock,
        private ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = SiteContext::fromRequest($request);
        if ($context === null || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $handler->handle($request);
        }
        $nonce = $request->getAttribute(CspNonce::class);
        $nonce = $nonce instanceof CspNonce ? $nonce->value : null;
        $key = $nonce === null ? null : $this->cache->keyFor($request, $context->site);
        // Marketing parameters aren't in the key, but a redirect takes them along to where it sends the visitor: a
        // request with them never fills the cache, and gets a kept redirect fresh (H-1.9).
        $query = $request->getUri()->getQuery() !== '';
        if ($key !== null) {
            $hit = $this->cache->fetch($context->site, $context->container, $key);
            if ($hit !== null && !($query && $hit->status === 301)) {
                return $this->hit($request, $context, $hit, (string) $nonce);
            }
        }

        $state = new PageCacheRequest();
        // The handler notes what the page was here ({@see \SightPress\Core\Http\RequestAnsweredMiddleware} uses the same one).
        $request = $state->attachTo($request)->withAttribute(AnsweredResource::class, new AnsweredResource());
        try {
            $response = $handler->handle($request);
        } catch (HttpNotFoundException|HttpGoneException $exception) {
            // Only for requests it may keep: a signed-in visitor's error page is in their own language.
            if (!$state->isCacheable() || $key === null) {
                throw $exception;
            }
            $response = $this->errors->respond($request, $exception)->withHeader('Cache-Control', 'public');
        }
        if (!$state->isCacheable() || !self::isPublic($response)) {
            return $response;
        }

        $body = (string) $response->getBody();
        $page = new CachedPage(
            $response->getStatusCode(),
            self::headers($response, $nonce),
            $nonce === null ? $body : str_replace($nonce, CachedPage::NONCE, $body),
            $state->tags->all(),
            self::answered($request),
        );
        if ($key !== null && !$query && self::keepable($response)) {
            $this->cache->keep($context->site, $context->container, $key, $page);
        }

        return $this->notModified($request, $response
            ->withHeader('Cache-Control', $this->config->publicCacheControl())
            ->withHeader('ETag', $page->etag()));
    }

    private function hit(ServerRequestInterface $request, SiteContext $context, CachedPage $page, string $nonce): ResponseInterface
    {
        $response = $this->responses->createResponse($page->status);
        foreach ($page->headers as $name => $values) {
            // The headers of a response SightPress made, kept with the cached page.
            /** @psalm-suppress TaintedInput */
            $response = $response->withHeader($name, array_map(static fn (string $value): string => str_replace(CachedPage::NONCE, $nonce, $value), $values));
        }
        $response->getBody()->write(str_replace(CachedPage::NONCE, $nonce, $page->body));
        $this->tell($request, $context, $page);

        return $this->notModified($request, $response
            ->withHeader('Cache-Control', $this->config->publicCacheControl())
            ->withHeader('ETag', $page->etag()));
    }

    /**
     * Analytics and other listeners hear about a hit as about any other answered request: after it is sent, with
     * what it showed, never signed in (H-2.2).
     */
    private function tell(ServerRequestInterface $request, SiteContext $context, CachedPage $page): void
    {
        $resource = new AnsweredResource();
        $kind = $page->answered['kind'] ?? null;
        $pageId = $page->answered['page'] ?? null;
        $locale = $page->answered['locale'] ?? null;
        if (is_int($pageId) && is_string($locale)) {
            $resource->page($pageId, $locale, $kind === AnsweredResource::MARKDOWN);
        } elseif (is_string($kind)) {
            $resource->file($kind);
        }
        $status = $page->status;
        $at = $this->clock->now();
        $this->after->add(static function () use ($context, $request, $status, $resource, $at): void {
            Services::get($context->container, EventDispatcherInterface::class)
                ->dispatch(new RequestAnswered($request, $status, $resource, false, $at));
        });
    }

    private function notModified(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $etag = $response->getHeaderLine('ETag');
        $match = array_map(trim(...), explode(',', $request->getHeaderLine('If-None-Match')));
        if ($response->getStatusCode() !== 200 || (!in_array($etag, $match, true) && !in_array('*', $match, true))) {
            return $response;
        }
        $notModified = $this->responses->createResponse(304);
        foreach (['Cache-Control', 'ETag', 'Content-Language', 'Vary', 'Link'] as $name) {
            if ($response->hasHeader($name)) {
                // Headers of the response SightPress just made.
                /** @psalm-suppress TaintedInput */
                $notModified = $notModified->withHeader($name, $response->getHeader($name));
            }
        }

        return $notModified;
    }

    /**
     * Whether the handler said anyone may get the response: `public`, or nothing at all.
     */
    private static function isPublic(ResponseInterface $response): bool
    {
        $control = strtolower($response->getHeaderLine('Cache-Control'));

        return !$response->hasHeader('Set-Cookie')
            && !str_contains($control, 'private')
            && !str_contains($control, 'no-store')
            && !str_contains($control, 'no-cache');
    }

    /**
     * Whether the response may be kept: a status worth keeping, and nothing that differs between visitors.
     */
    private static function keepable(ResponseInterface $response): bool
    {
        $vary = array_filter(array_map(static fn (string $name): string => strtolower(trim($name)), explode(',', $response->getHeaderLine('Vary'))), static fn (string $name): bool => $name !== '');

        return in_array($response->getStatusCode(), self::KEPT_STATUSES, true)
            && array_diff($vary, ['accept']) === [];
    }

    /**
     * @return array<string, list<string>>
     */
    private static function headers(ResponseInterface $response, ?string $nonce): array
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            if (in_array(strtolower((string) $name), ['cache-control', 'etag', 'set-cookie', 'date', 'content-length'], true)) {
                continue;
            }
            $headers[(string) $name] = array_values(array_map(static fn (string $value): string => $nonce === null ? $value : str_replace($nonce, CachedPage::NONCE, $value), $values));
        }

        return $headers;
    }

    /**
     * @return array{kind?: string, page?: int, locale?: string}
     */
    private static function answered(ServerRequestInterface $request): array
    {
        $resource = AnsweredResource::fromRequest($request);

        return array_filter(['kind' => $resource?->kind(), 'page' => $resource?->pageId(), 'locale' => $resource?->locale()], static fn (mixed $value): bool => $value !== null);
    }
}
