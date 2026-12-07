<?php

declare(strict_types=1);

namespace SightPress\Core\Menu;

use SightPress\Core\Menu\Contract\MenuName;
use SightPress\Core\Page\Contract\MovedAddresses;
use SightPress\Core\Page\Contract\PageLink;
use SightPress\Core\Page\Contract\PageLinks;
use SightPress\Core\Page\Contract\PublicPageRendering;
use SightPress\Core\Page\Contract\PublicScreenRendering;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Cache\CacheTags;
use SightPress\Module\Cache\ReadCache;

/**
 * Puts the menus and the breadcrumbs on every page of the public site, in the page's language (three queries: the
 * two menus, then every page they and the breadcrumbs need).
 *
 * A menu entry shows its own text in that language, else — for a page — the page's title in it (a link falls back to
 * its main text). An entry is left out, with the entries under it, when the visitor can't open what it leads to: a
 * page that isn't published in that language, a members-only page (or a page of a members-only site) for someone who
 * isn't signed in, an entry marked for members only, or a link to an address whose page was deleted. Links to an
 * address of the site whose page moved lead to its new address. The entry for the page being read is `current`
 * (`aria-current="page"`), in every language.
 *
 * @phpstan-type Entry array{label: string, url: string, children: list<mixed>}
 *
 * For visitors who aren't signed in, the menus of each language come from the read cache (H-2.3): they are the same
 * for all of them. Anything that changes them (a menu, a page's title, address or visibility, a redirect) purges the
 * whole site's caches, so they are never older than the pages.
 */
final readonly class PublicMenus
{
    /** The read cache's name for them (module-interface `ReadCache`). */
    private const string CACHE = 'menu';

    public function __construct(
        private MenuEditor $menus,
        private PageLinks $pages,
        private MovedAddresses $addresses,
        private Site $site,
        private ReadCache $cache,
    ) {
    }

    /**
     * The menus and, below the home page, the breadcrumb: on a page, the pages above it; on another public screen
     * (search results), the home page then the screen.
     */
    public function __invoke(PublicPageRendering|PublicScreenRendering $event): void
    {
        $signedIn = Actor::fromRequest($event->request)->isSignedIn();
        $ancestors = $event instanceof PublicPageRendering ? $event->ancestorIds : [];
        $menus = $signedIn
            ? $this->menus($event->locale, true, $ancestors)
            : $this->cache->get(self::CACHE, 'public.' . $event->locale, fn (): array => $this->menus($event->locale, false, []), [CacheTags::menu(MenuName::Main->value), CacheTags::menu(MenuName::Footer->value)]);
        $readable = $menus['links'];
        $missing = array_values(array_diff($ancestors, array_keys($readable)));
        if ($missing !== []) {
            $readable += array_filter($this->pages->find($missing, $event->locale), static fn (PageLink $link): bool => $link->public || ($signedIn && $link->published));
        }

        $event->set('main_menu', self::current($menus['main'], $event->url));
        $event->set('footer_menu', self::current($menus['footer'], $event->url));
        if ($event instanceof PublicScreenRendering || !$event->home) {
            $crumbs = [['label' => null, 'url' => $event->locale === $this->site->defaultLocale ? '/' : '/' . strtolower($event->locale)]];
            foreach ($ancestors as $id) {
                if (isset($readable[$id])) {
                    $crumbs[] = ['label' => $readable[$id]->title, 'url' => $readable[$id]->url];
                }
            }
            $crumbs[] = ['label' => $event->title, 'url' => $event->url];
            $event->set('breadcrumbs', $crumbs);
        }
    }

    /**
     * Both menus in a language as a visitor may see them, and the pages they (and the breadcrumb's `$ancestors`) lead
     * to: two queries for the menus, one for the pages.
     *
     * @param list<int> $ancestors
     *
     * @return array{main: list<Entry>, footer: list<Entry>, links: array<int, PageLink>}
     */
    private function menus(string $locale, bool $signedIn, array $ancestors): array
    {
        $main = $this->menus->tree(MenuName::Main);
        $footer = $this->menus->tree(MenuName::Footer);
        $links = $this->pages->find([...MenuNode::pageIds($main), ...MenuNode::pageIds($footer), ...$ancestors], $locale);
        $readable = array_filter($links, static fn (PageLink $link): bool => $link->public || ($signedIn && $link->published));

        return [
            'main' => $this->entries($main, $readable, $locale, $signedIn),
            'footer' => $this->entries($footer, $readable, $locale, $signedIn),
            'links' => $readable,
        ];
    }

    /**
     * The entries with the one for the page being read marked `current`.
     *
     * @param list<Entry> $entries
     *
     * @return list<array<string, mixed>> {label, url, current, children}
     */
    private static function current(array $entries, string $url): array
    {
        return array_map(static function (array $entry) use ($url): array {
            /** @var list<Entry> $children entries all the way down */
            $children = $entry['children'];

            return ['label' => $entry['label'], 'url' => $entry['url'], 'current' => $entry['url'] === $url, 'children' => self::current($children, $url)];
        }, $entries);
    }

    /**
     * @param list<MenuNode>       $nodes
     * @param array<int, PageLink> $links the pages the visitor may open, in the page's language
     *
     * @return list<Entry>
     */
    private function entries(array $nodes, array $links, string $locale, bool $signedIn): array
    {
        $entries = [];
        foreach ($nodes as $node) {
            $item = $node->item;
            if ($item->isMembersOnly() && !$signedIn) {
                continue;
            }
            $label = $item->labelIn($locale, $this->site->defaultLocale);
            $pageId = $item->pageId();
            if ($pageId !== null) {
                $link = $links[$pageId] ?? null;
                if ($link === null) {
                    continue;
                }
                [$label, $url] = [$label ?? $link->title, $link->url];
            } else {
                $url = $this->addresses->follow((string) $item->url());
                if ($url === null) {
                    continue;
                }
                $label = (string) $label;
            }
            $entries[] = ['label' => $label, 'url' => $url, 'children' => $this->entries($node->children, $links, $locale, $signedIn)];
        }

        return $entries;
    }
}
