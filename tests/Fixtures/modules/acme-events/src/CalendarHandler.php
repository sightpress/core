<?php

declare(strict_types=1);

namespace Acme\Events;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Module\Cache\CacheTags;
use SightPress\Module\Http\PublicScreen;
use SightPress\Module\Http\Screens;

/**
 * `/events`: every event, the same for every visitor, so the route opts into the page cache (module-interface 0.7)
 * and tags the page with the list, which adding an event purges.
 */
final readonly class CalendarHandler implements RequestHandlerInterface
{
    public function __construct(
        private Screens $screens,
        private EventStore $events,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        CacheTags::of($request)->add('acme_event:list');

        return $this->screens->public($request, new PublicScreen('Events', '@acme_events/calendar.html.twig', ['events' => $this->events->cached()]));
    }
}
