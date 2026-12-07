<?php

declare(strict_types=1);

namespace SightPress\Core\Page;

use SightPress\Core\Cache\Contract\PageTags;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Module\Cache\CacheTags;
use SightPress\Module\Cache\PageCachePurger;
use SightPress\Module\Event\PageMoved;
use SightPress\Module\Event\PagePurged;
use SightPress\Module\Event\PageSaved;
use SightPress\Module\Event\PageTransitioned;
use SightPress\Module\Event\RevisionRestored;
use SightPress\Module\Event\TranslationPublished;

/**
 * Keeps the page cache in step with pages (H-2.1, ADR-0096), through the same purger a module uses (MI-0.7).
 *
 * A save of a page that is on the site, which changes only what the page itself shows (its blocks, description, SEO
 * title, canonical address), drops that page (`page:<id>`) and the files that list every page's content
 * (`pages:list`). Anything that can show on other pages drops the whole site: the workflow's steps (publishing,
 * unpublishing, scheduled ones too), a changed title, address, summary, picture or visibility, a restored revision,
 * moving or deleting pages. A save of a page that isn't published purges nothing: visitors never saw it.
 */
final readonly class PageCachePurge
{
    /** Events it listens to. */
    public const array EVENTS = [PageSaved::class, RevisionRestored::class, PageTransitioned::class, TranslationPublished::class, PageMoved::class, PagePurged::class];

    /** Revision fields only the page's own response shows. */
    private const array OWN_FIELDS = ['blocks', 'description', 'seo_title', 'canonical_url', 'exclude_from_site_search', 'machine_drafted'];

    public function __construct(
        private PageCachePurger $purger,
        private PageRepository $pages,
    ) {
    }

    public function __invoke(object $event): void
    {
        if ($event instanceof PageSaved) {
            $this->saved($event->pageId, $event->revision);
        } elseif ($event instanceof RevisionRestored) {
            $this->saved($event->pageId, null);
        } else {
            $this->purger->purgeSite();
        }
    }

    private function saved(int $pageId, ?int $revision): void
    {
        $page = $this->pages->find($pageId);
        if ($page !== null && $page->state() !== PageState::Published) {
            return;
        }
        $now = $page === null || $revision === null ? null : $this->pages->revision($page, $revision);
        $before = $page === null || $revision === null ? null : $this->pages->revision($page, $revision - 1);
        if ($now !== null && $before !== null && self::shown($now->snapshot()) === self::shown($before->snapshot())) {
            $this->purger->purgeTags(CacheTags::page($pageId), PageTags::LIST);

            return;
        }
        $this->purger->purgeSite();
    }

    /**
     * What of a revision other pages can show: everything but the fields only the page's own response shows.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     */
    private static function shown(array $snapshot): array
    {
        $translations = is_array($snapshot['translations'] ?? null) ? $snapshot['translations'] : [];
        $snapshot['translations'] = array_map(
            static fn (mixed $translation): mixed => is_array($translation) ? array_diff_key($translation, array_flip(self::OWN_FIELDS)) : $translation,
            $translations,
        );

        return $snapshot;
    }
}
