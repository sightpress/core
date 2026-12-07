<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

/**
 * When the browser loads a picture (ADR-0099). The picture that is most likely the largest thing people see first (the
 * page's Largest Contentful Paint) loads at once and before the others; pictures near the top load at once; all the
 * others wait until the reader scrolls near them, so a page with many pictures doesn't fetch them all up front.
 */
enum ImageLoading: string
{
    /** At once and first: the page's main picture. Never lazy, `fetchpriority="high"`. */
    case Priority = 'priority';

    /** At once, decoded off the main thread: a picture near the top that isn't the main one, or a logo. */
    case Eager = 'eager';

    /** When the reader scrolls near it, decoded off the main thread. */
    case Lazy = 'lazy';

    /**
     * The attributes of an `<img>` that say so.
     */
    public function attributes(): string
    {
        return match ($this) {
            self::Priority => 'loading="eager" fetchpriority="high"',
            self::Eager => 'loading="eager" decoding="async"',
            self::Lazy => 'loading="lazy" decoding="async"',
        };
    }
}
