<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin;

use DateTimeImmutable;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\Contract\PageSubject;

/**
 * One page as the admin's lists need it, read with {@see PageRows} without its blocks: where it is in the tree, its
 * state, who wrote it, and the title and address of each of its translations. It answers the page voter's questions,
 * so whether it may be opened is decided as for the page itself.
 */
final readonly class PageRow implements PageSubject
{
    /**
     * @param array<string, array{title: string, path: string, machine: bool}> $translations by locale, sorted
     */
    public function __construct(
        public int $id,
        public ?int $parentId,
        public string $treePath,
        public int $depth,
        public PageState $state,
        public bool $public,
        public ?int $author,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $publishAt,
        public ?DateTimeImmutable $unpublishAt,
        public array $translations,
    ) {
    }

    public function authorId(): ?int
    {
        return $this->author;
    }

    public function state(): PageState
    {
        return $this->state;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    /**
     * The locale the page is shown in: the site's main language, else its first translation; null without any.
     */
    public function shownLocale(string $defaultLocale): ?string
    {
        if (isset($this->translations[$defaultLocale])) {
            return $defaultLocale;
        }
        $first = array_key_first($this->translations);

        return $first === null ? null : (string) $first;
    }

    /**
     * The title in the locale {@see shownLocale()} picks, or null when the page has no translation yet.
     */
    public function title(string $defaultLocale): ?string
    {
        $locale = $this->shownLocale($defaultLocale);

        return $locale === null ? null : $this->translations[$locale]['title'];
    }

    /**
     * Ids of the pages above this one, top first (from its tree path).
     *
     * @return list<int>
     */
    public function ancestorIds(): array
    {
        return self::above($this->treePath, $this->id);
    }

    /**
     * Ids of the pages above a page, top first, from its tree path (`/3/12/40/` for page 40 gives 3 and 12).
     *
     * @return list<int>
     */
    public static function above(string $treePath, int $id): array
    {
        $ids = array_map(intval(...), array_values(array_filter(explode('/', $treePath), static fn (string $part): bool => $part !== '')));

        return array_values(array_filter($ids, static fn (int $each): bool => $each !== $id));
    }
}
