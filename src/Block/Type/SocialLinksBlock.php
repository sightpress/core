<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\Rule\SocialColourRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Block\Social\SocialIcons;
use SightPress\Core\Block\Social\SocialLinks;
use SightPress\Core\Content\BlockIconCatalogue;
use SightPress\Core\Theme\Contract\BlockColours;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockIcon;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * Links to the site's profiles on other sites, from the site settings, as a list with icons. Text always names each
 * link, shown or only for screen readers; the icon is decoration. Icons take the text colour, or the brand's: then a
 * brand colour that is hard to see on the background falls back to the text colour (by CSS classes, in each colour
 * scheme and on each block background), or sits in a badge of the brand's colour with a glyph that contrasts with it.
 */
final readonly class SocialLinksBlock implements StyledBlockType
{
    public const string MONOCHROME = 'monochrome';

    public const string BRAND = 'brand';

    public const string BADGE = 'brand_badge';

    public function __construct(
        private SocialLinks $links,
        private BlockIconCatalogue $icons,
        private BlockColours $colours,
    ) {
    }

    public function name(): string
    {
        return 'social_links';
    }

    public function label(): string
    {
        return 'Links to social networks';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['colour', 'text'],
            'properties' => [
                'colour' => ['title' => 'Colour of the icons', 'description' => 'The links come from the site settings (“Profiles on other sites”).', 'enum' => [self::MONOCHROME, self::BRAND, self::BADGE], 'enumLabels' => ['monochrome' => 'The colour of the text', 'brand' => 'Brand colours, where they are easy to see', 'brand_badge' => 'Badges in brand colours']],
                'text' => ['title' => 'Names of the networks', 'enum' => ['visible', 'hidden'], 'enumLabels' => ['visible' => 'Shown next to the icons', 'hidden' => 'Only for screen readers']],
                'changes' => [
                    'title' => 'Changes to links',
                    'type' => 'array',
                    'maxItems' => 30,
                    'items' => [
                        'title' => 'Change',
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['url'],
                        'properties' => [
                            'url' => ['title' => 'Address of the profile', 'description' => 'Exactly as in the site settings.', 'type' => 'string', 'maxLength' => 2000, 'format' => SchemaConstraints::FORMAT_LINK],
                            'label' => ['title' => 'Name to show', 'type' => 'string', 'maxLength' => 100],
                            'icon' => ['title' => 'Icon', 'description' => 'The name of an icon, for example "mastodon", when the address doesn\'t say which network it is. "link" is the plain one.', 'type' => 'string', 'maxLength' => 50, 'pattern' => '^[a-z][a-z0-9-]*$'],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([], [BlockOption::Align, BlockOption::Background, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $colour = in_array($data['colour'] ?? null, [self::BRAND, self::BADGE], true) ? $data['colour'] : self::MONOCHROME;
        $hidden = ($data['text'] ?? null) === 'hidden';
        $items = '';
        foreach ($this->links->links($data) as $link) {
            $class = 'block-social-links__link' . ($colour === self::BRAND ? $this->fallbacks($link['icon']) : '');
            $items .= '<li><a class="' . $class . '" rel="me" href="' . Html::e($link['url']) . '">' . $this->icon($link['icon'], $colour)
                . '<span' . ($hidden ? ' class="visually-hidden"' : '') . '>' . Html::e($link['name']) . '</span></a></li>';
        }

        return $items === '' ? '' : '<ul class="block-social-links' . ($hidden ? ' block-social-links--icons' : '') . '" role="list">' . $items . '</ul>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        return implode("\n", array_map(
            static fn (array $link): string => '- [' . Html::markdown($link['name']) . '](' . Html::markdownUrl($link['url']) . ')',
            $this->links->links($data),
        ));
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new SocialColourRule($this->links, $this->colours)];
    }

    /**
     * The icon as inline SVG. Colours are SVG attributes, not styles, so any stylesheet rule (the fallbacks, forced
     * colours) is stronger.
     */
    private function icon(?BlockIcon $icon, string $colour): string
    {
        $svg = ($icon === null ? null : $this->icons->svg($icon->name)) ?? $this->icons->svg(SocialIcons::GENERIC) ?? '';
        $brand = $icon?->brandColour;
        if ($svg === '' || $brand === null || $colour === self::MONOCHROME) {
            return $svg;
        }
        if ($colour === self::BRAND) {
            return str_replace('<svg ', '<svg color="' . $brand . '" ', $svg);
        }

        return '<svg class="block-social-links__badge" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" aria-hidden="true" focusable="false"><circle cx="20" cy="20" r="20" fill="' . $brand . '"/>'
            . str_replace('<svg ', '<svg x="10" y="10" width="20" height="20" color="' . self::glyph($brand) . '" ', $svg) . '</svg>';
    }

    /**
     * White or black, whichever is easier to see on the brand colour: one of them always has 4.5:1.
     */
    private static function glyph(string $brand): string
    {
        $channels = array_map(static function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($brand, 1), 2));
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        return 1.05 / ($luminance + 0.05) >= 4.5 ? '#ffffff' : '#000000';
    }

    private function fallbacks(?BlockIcon $icon): string
    {
        $brand = $icon?->brandColour;

        return $brand === null ? '' : implode('', array_map(static fn (string $on): string => ' not-on-' . $on, $this->colours->hardToSeeOn($brand)));
    }
}
