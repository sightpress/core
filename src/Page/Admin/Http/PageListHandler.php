<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Http;

use SightPress\Core\Template\LanguageName;
use SightPress\Core\Template\Message;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Admin\PageFilter;
use SightPress\Core\Page\Admin\PageRow;
use SightPress\Core\Page\Admin\PageRows;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageAddresses;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\Authorizer;
use SightPress\Core\Rbac\Contract\PageAction;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\AccountDirectory;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * `/admin/pages`: the pages the person may open, one level of the tree at a time (H-2.9), so it reads the same on a
 * site with ten pages or ten thousand. It starts with the pages at the top level; each says how many pages are
 * under it, with a link to them (`?under=<id>`), and a breadcrumb says where the list is. A page the person may not
 * open is listed (as "a page you can't open") only when pages below it may be. Filters by state, by text in a title
 * and "only my pages" turn it into a flat list of the pages that match, sorted by title or by their last change,
 * each saying which pages it is under. Every list comes {@see PageRows::PER_PAGE} pages at a time, with plain links
 * to the others.
 */
final readonly class PageListHandler implements RequestHandlerInterface
{
    /** Permissions that let someone use the page screens. */
    public const array PERMISSIONS = ['page.edit.own', 'page.edit.any', 'page.publish'];

    public function __construct(
        private AdminScreens $screens,
        private PageRows $rows,
        private PageAddresses $addresses,
        private Authorizer $authorizer,
        private AccountDirectory $accounts,
        private Site $site,
    ) {
    }

    public static function mayUse(Actor $actor): bool
    {
        foreach (self::PERMISSIONS as $permission) {
            if ($actor->has($permission)) {
                return true;
            }
        }

        return false;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!self::mayUse($actor)) {
            throw new HttpForbiddenException($request);
        }
        $query = $request->getQueryParams();
        $filter = PageFilter::fromQuery($query);
        $requested = is_string($query['page'] ?? null) && ctype_digit($query['page']) ? (int) $query['page'] : 1;

        $context = $filter->isSet()
            ? $this->matches($actor, $filter, $requested)
            : $this->level($request, $actor, is_string($query['under'] ?? null) && ctype_digit($query['under']) ? (int) $query['under'] : null, $requested);

        return $this->screens->render($request, '@page_admin/list.html.twig', $context + [
            'filtered' => $filter->isSet(),
            'filters' => ['state' => $filter->state === null ? '' : $filter->state->value, 'q' => $filter->text, 'mine' => $filter->mine, 'sort' => $filter->sort],
            'states' => array_combine(
                array_map(static fn (PageState $s): string => $s->value, PageState::cases()),
                array_map(PageAdmin::stateLabel(...), PageState::cases()),
            ),
            'sorts' => [PageRows::BY_TITLE => new Message('Title, A to Z'), PageRows::BY_CHANGE => new Message('Last changed, newest first')],
            'can_create' => $actor->has('page.create'),
        ]);
    }

    /**
     * The pages that match the filters, a screenful at a time, each with the titles of the pages above it.
     *
     * @return array<string, mixed>
     */
    private function matches(Actor $actor, PageFilter $filter, int $requested): array
    {
        $total = $this->rows->countMatching($actor, $filter);
        [$number, $pages] = self::paging($total, $requested);
        $found = $this->rows->matching($actor, $filter, ($number - 1) * PageRows::PER_PAGE);
        $above = $this->rows->rows(array_merge([], ...array_map(static fn (PageRow $row): array => $row->ancestorIds(), $found)));
        $names = $this->authorNames($found);

        return [
            'matches' => array_map(fn (PageRow $row): array => $this->entry($row, $actor, $names) + [
                'above' => array_map(fn (int $id): ?string => isset($above[$id]) ? $this->titleOf($above[$id], $actor) : null, $row->ancestorIds()),
            ], $found),
            'parent' => null,
            'total' => $total,
            'paging' => self::pagingContext($number, $pages, $total, $filter->query()),
        ];
    }

    /**
     * One level of the tree: the pages under a page (or at the top), with where that page is and how many pages are
     * under each one.
     *
     * @return array<string, mixed>
     */
    private function level(ServerRequestInterface $request, Actor $actor, ?int $under, int $requested): array
    {
        $parent = null;
        $trail = [];
        if ($under !== null) {
            $parent = $this->rows->rows([$under])[$under] ?? throw new HttpNotFoundException($request, 'There is no page with that number.');
            $known = $this->rows->rows($parent->ancestorIds());
            foreach ($parent->ancestorIds() as $id) {
                $trail[] = ['id' => $id, 'title' => isset($known[$id]) ? $this->titleOf($known[$id], $actor) : null];
            }
        }
        $total = $this->rows->countLevel($actor, $under);
        $open = $parent !== null && $this->authorizer->can($actor, PageAction::View->value, $parent);
        if ($parent !== null && !$open && $total === 0) {
            throw new HttpNotFoundException($request, 'There is no page with that number.');
        }
        [$number, $pages] = self::paging($total, $requested);
        $found = $this->rows->level($actor, $under, ($number - 1) * PageRows::PER_PAGE);
        $counts = $this->rows->childCounts($actor, array_map(static fn (PageRow $row): int => $row->id, $found));
        $names = $this->authorNames($found);

        return [
            'tree' => array_map(fn (PageRow $row): array => $this->entry($row, $actor, $names) + ['under' => $counts[$row->id] ?? 0], $found),
            'parent' => $parent === null ? null : [
                'id' => $parent->id,
                'title' => $this->titleOf($parent, $actor),
                'open' => $open,
                'room' => $open && $parent->depth < Page::MAX_DEPTH - 1 && $parent->state !== PageState::Trash,
            ],
            'trail' => $trail,
            'total' => $total,
            'paging' => self::pagingContext($number, $pages, $total, $under === null ? '' : 'under=' . $under),
        ];
    }

    /**
     * @param array<int, string> $names
     *
     * @return array{id: int, title: string|Message, locale: string, url: ?string, state: PageState, state_label: string, author: ?string, updated: \DateTimeImmutable, publish_at: ?\DateTimeImmutable, unpublish_at: ?\DateTimeImmutable, mine: bool, open: bool, home: bool, machine: list<LanguageName>}
     */
    private function entry(PageRow $row, Actor $actor, array $names): array
    {
        $locale = $row->shownLocale($this->site->defaultLocale);
        $translation = $locale === null ? null : $row->translations[$locale];

        return [
            'id' => $row->id,
            'title' => $translation['title'] ?? new Message('Page {id}', ['id' => (string) $row->id]),
            'locale' => $locale ?? $this->site->defaultLocale,
            'url' => $translation === null || $locale === null ? null : $this->addresses->urlOf($row->id, $locale, $translation['path']),
            'state' => $row->state,
            'state_label' => PageAdmin::stateLabel($row->state),
            'author' => $row->author === null ? null : ($names[$row->author] ?? null),
            'updated' => $row->updatedAt,
            'publish_at' => $row->publishAt,
            'unpublish_at' => $row->unpublishAt,
            'mine' => $actor->is($row->author),
            'open' => $this->authorizer->can($actor, PageAction::View->value, $row),
            'home' => $this->addresses->isHomeId($row->id),
            // Only in the site's languages, and not at all with one: a removed language's translations stay hidden.
            'machine' => $this->site->isMultilingual() ? array_values(array_map(
                static fn (string $code): LanguageName => new LanguageName($code),
                array_keys(array_filter($row->translations, fn (array $each, string $code): bool => $each['machine'] && in_array($code, $this->site->locales, true), ARRAY_FILTER_USE_BOTH)),
            )) : [],
        ];
    }

    /**
     * A page's title for the breadcrumb and the "Under:" line; null for a page the person can't open.
     */
    private function titleOf(PageRow $row, Actor $actor): ?string
    {
        return $this->authorizer->can($actor, PageAction::View->value, $row)
            ? ($row->title($this->site->defaultLocale) ?? sprintf('Page %d', $row->id))
            : null;
    }

    /**
     * The screenful asked for (kept within the list) and how many there are.
     *
     * @return array{int, int}
     */
    private static function paging(int $total, int $requested): array
    {
        $pages = max(1, (int) ceil($total / PageRows::PER_PAGE));

        return [min($pages, max(1, $requested)), $pages];
    }

    /**
     * @return array{page: int, pages: int, from: int, to: int, url: string}
     */
    private static function pagingContext(int $number, int $pages, int $total, string $query): array
    {
        $from = ($number - 1) * PageRows::PER_PAGE;

        return [
            'page' => $number,
            'pages' => $pages,
            'from' => min($total, $from + 1),
            'to' => min($total, $from + PageRows::PER_PAGE),
            // A pattern for Twig's `format`: any % in the query is doubled.
            'url' => str_replace('%', '%%', PageAdmin::PATH . '?' . ($query === '' ? '' : $query . '&')) . 'page=%d',
        ];
    }

    /**
     * @param list<PageRow> $rows
     *
     * @return array<int, string>
     */
    private function authorNames(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (PageRow $row): ?int => $row->author, $rows), static fn (?int $id): bool => $id !== null)));
        $names = [];
        foreach ($this->accounts->findAccounts($ids) as $account) {
            $names[(int) $account->id()] = $account->effectiveName();
        }

        return $names;
    }
}
