<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

/**
 * A page whose content starts with its own title: a `hero` whose heading is the page's title, the first block of the
 * page. Its heading is then the page's only `<h1>`, so the theme's layout leaves out its own title and lead
 * (`title_in_content`, theme-interface 0.4).
 */
final class PageTitle
{
    public const string BLOCK = 'hero';

    public const string FIELD = 'heading_is_page_title';

    private const string HEADING = '#<h1 (class="block-hero__heading")>(.*?)</h1>#s';

    /**
     * @param array<array-key, mixed> $blocks
     */
    public static function inContent(array $blocks): bool
    {
        $first = $blocks[0] ?? null;

        return is_array($first) && self::of($first);
    }

    /**
     * @param array<array-key, mixed> $block
     */
    public static function of(array $block): bool
    {
        return ($block['type'] ?? null) === self::BLOCK && is_array($block['data'] ?? null) && ($block['data'][self::FIELD] ?? null) === true;
    }

    /**
     * The content with the hero's heading as a level 2 heading, for a layout that shows the page's title anyway.
     */
    public static function demote(string $html): string
    {
        return (string) preg_replace(self::HEADING, '<h2 $1>$2</h2>', $html, 1);
    }
}
