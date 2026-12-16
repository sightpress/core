<?php

declare(strict_types=1);

namespace SightPress\Core\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Http\Error\SiteInMaintenanceException;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\SiteContext;
use Throwable;

/**
 * Answers every request for a site in maintenance mode with its maintenance page (H-4.2): `503` with `Retry-After`,
 * never kept by the page cache or a CDN, never indexed. It runs as soon as the site is known, before the page cache,
 * the session and routing, so no cached page is served, no session starts and nobody (admins neither, stage-7 gap 2)
 * can change anything while migrations run.
 *
 * When the flag can't be read (the site's database doesn't answer), the request goes on as it would without
 * maintenance mode, and fails or not as it would have.
 */
final readonly class MaintenanceMiddleware implements MiddlewareInterface
{
    public function __construct(private SiteMaintenance $maintenance)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = SiteContext::fromRequest($request);
        if ($context !== null) {
            try {
                $state = $this->maintenance->state($context->site, $context->container);
            } catch (Throwable) {
                $state = null;
            }
            if ($state !== null) {
                throw new SiteInMaintenanceException($request, $context->site->name, $state->message);
            }
        }

        return $handler->handle($request);
    }
}
