<?php

declare(strict_types=1);

namespace Acme\Events;

use Doctrine\DBAL\Connection;
use SightPress\Module\Cache\PageCachePurger;
use SightPress\Module\Cache\ReadCache;

/**
 * The module's own table, through the site's DBAL connection. The list of events is read through the read cache, and
 * adding an event drops it and the cached pages that showed the list (module-interface 0.7).
 */
final readonly class EventStore
{
    public function __construct(
        private Connection $connection,
        private ReadCache $cache,
        private PageCachePurger $purger,
    ) {
    }

    public function add(string $slug, string $title, string $startsAt): void
    {
        $this->connection->insert('acme_events_event', ['slug' => $slug, 'title' => $title, 'starts_at' => $startsAt]);
        $this->cache->delete(EventsModule::ID, 'all');
        $this->purger->purgeTags('acme_event:list');
    }

    /**
     * @return list<array{slug: string, title: string, starts_at: string}>
     */
    public function cached(): array
    {
        return $this->cache->get(EventsModule::ID, 'all', $this->all(...), ['acme_event:list']);
    }

    /**
     * @return list<array{slug: string, title: string, starts_at: string}>
     */
    public function all(): array
    {
        /** @var list<array{slug: string, title: string, starts_at: string}> */
        return $this->connection->createQueryBuilder()->select('slug', 'title', 'starts_at')->from('acme_events_event')->orderBy('starts_at')->fetchAllAssociative();
    }

    /**
     * @return array{slug: string, title: string, starts_at: string}|null
     */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $event) {
            if ($event['slug'] === $slug) {
                return $event;
            }
        }

        return null;
    }
}
