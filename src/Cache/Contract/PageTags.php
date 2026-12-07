<?php

declare(strict_types=1);

namespace SightPress\Core\Cache\Contract;

/**
 * Core's own cache tags beyond the kinds of {@see \SightPress\Module\Cache\CacheTags}, for core modules that tag or
 * purge them (they require the `cache` module).
 */
final class PageTags
{
    /** Files that list every page, or every page's content: sitemaps, `llms.txt`, `llms-full.txt`, `robots.txt`. */
    public const string LIST = 'pages:list';
}
