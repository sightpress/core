<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\SiteBlockContext;
use SightPress\Module\Block\BlockContext;

/**
 * The buttons of a block (`button_group`, `hero`): links styled as buttons, in a real list when there is more than
 * one. At most one is primary ({@see \SightPress\Core\Block\Rule\ButtonsRule}); a button without a style is secondary.
 */
final class ButtonList
{
    public const string KEY = 'buttons';

    /**
     * @param array<string, mixed> $data the block's data
     */
    public static function html(array $data, string $class): string
    {
        $links = [];
        foreach (Html::items($data, self::KEY) as $button) {
            $links[] = sprintf(
                '<a class="%s" href="%s">%s</a>',
                ($button['style'] ?? 'secondary') === 'primary' ? 'button' : 'button button--secondary',
                Html::url(Html::text($button, 'url')),
                Html::e(Html::text($button, 'text')),
            );
        }

        if (count($links) < 2) {
            return $links === [] ? '' : '<p class="' . $class . '">' . $links[0] . '</p>';
        }

        return '<ul class="' . $class . '" role="list"><li>' . implode('</li><li>', $links) . '</li></ul>';
    }

    /**
     * @param array<string, mixed> $data the block's data
     */
    public static function markdown(array $data, BlockContext $context): string
    {
        $lines = [];
        foreach (Html::items($data, self::KEY) as $button) {
            $url = Html::text($button, 'url');
            $lines[] = '[' . Html::markdown(Html::text($button, 'text')) . '](' . Html::markdownUrl($context instanceof SiteBlockContext ? $context->linkUrl($url) : $url) . ')';
        }

        return count($lines) === 1 ? $lines[0] : implode("\n", array_map(static fn (string $line): string => '- ' . $line, $lines));
    }
}
