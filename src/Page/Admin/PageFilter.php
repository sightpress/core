<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin;

use SightPress\Core\Rbac\Contract\PageState;

/**
 * The filters of the page list: a state, text in a title, only the person's own pages; and how the pages that match
 * are sorted ({@see PageRows::BY_TITLE} or {@see PageRows::BY_CHANGE}).
 */
final readonly class PageFilter
{
    public string $sort;

    public function __construct(
        public ?PageState $state = null,
        public string $text = '',
        public bool $mine = false,
        string $sort = PageRows::BY_TITLE,
    ) {
        $this->sort = $sort === PageRows::BY_CHANGE ? PageRows::BY_CHANGE : PageRows::BY_TITLE;
    }

    /**
     * The filters of a request's query (`state`, `q`, `mine=1`, `sort`).
     *
     * @param array<array-key, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        return new self(
            PageState::tryFrom(is_string($query['state'] ?? null) ? $query['state'] : ''),
            mb_substr(trim(is_string($query['q'] ?? null) ? $query['q'] : ''), 0, 200),
            ($query['mine'] ?? null) === '1',
            is_string($query['sort'] ?? null) ? $query['sort'] : PageRows::BY_TITLE,
        );
    }

    /**
     * Whether any filter is set (the sort alone isn't one).
     */
    public function isSet(): bool
    {
        return $this->state !== null || $this->text !== '' || $this->mine;
    }

    /**
     * The filters as a query string, for the links to other screenfuls of the list.
     */
    public function query(): string
    {
        return http_build_query(array_filter([
            'q' => $this->text,
            'state' => $this->state->value ?? '',
            'mine' => $this->mine ? '1' : '',
            'sort' => $this->sort === PageRows::BY_TITLE ? '' : $this->sort,
        ], static fn (string $value): bool => $value !== ''), '', '&', PHP_QUERY_RFC3986);
    }
}
