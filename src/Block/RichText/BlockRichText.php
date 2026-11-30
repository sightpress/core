<?php

declare(strict_types=1);

namespace SightPress\Core\Block\RichText;

use SightPress\Core\Block\SiteBlockContext;
use SightPress\Module\Block\BlockContext;

/**
 * A block's rich text (already sanitised) in its other forms: Markdown with absolute links, and plain text.
 */
final class BlockRichText
{
    public static function markdown(string $html, BlockContext $context): string
    {
        return new HtmlToMarkdown(
            static fn (string $href): string => $context instanceof SiteBlockContext ? $context->linkUrl($href) : $href,
        )->convert($html);
    }

    /**
     * The words only, on one line, with a space between paragraphs, list items and the like.
     */
    public static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(?:br\b[^>]*|/(?:p|li|h[2-6]|dt|dd|blockquote|pre))>#i', '$0 ', $html)), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
