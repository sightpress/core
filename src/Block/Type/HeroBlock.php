<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Contract\PageTitle;
use SightPress\Core\Block\Html;
use SightPress\Core\Block\Rule\ButtonsRule;
use SightPress\Core\Block\Rule\HeroPictureRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * A large opening section: a heading, a short lead, up to two buttons and an optional picture beside the text or
 * behind it. Behind it, the theme's scrim is always drawn between the picture and the text, so the text is readable on
 * any picture. The heading may be the page's title, its only `<h1>` ({@see PageTitle}; only in the first block of a
 * page). The height follows the content, so nothing is cut off when zoomed, and there is no moving background.
 */
final class HeroBlock implements StyledBlockType
{
    public const string TEXT_ONLY = 'text_only';

    public const string IMAGE_START = 'image_start';

    public const string IMAGE_END = 'image_end';

    public const string IMAGE_BACKGROUND = 'image_background';

    public function name(): string
    {
        return 'hero';
    }

    public function label(): string
    {
        return 'Hero';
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
            'required' => ['heading', 'layout'],
            'properties' => [
                'heading' => ['title' => 'Heading', 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '\\S'],
                'heading_is_page_title' => ['title' => 'This heading is the title of the page (only in the first block): it takes the place of the page’s own title', 'type' => 'boolean'],
                'lead' => ['title' => 'Lead', 'description' => 'One or two short sentences under the heading.', 'type' => 'string', 'maxLength' => 300],
                'layout' => ['title' => 'Layout', 'description' => 'A picture behind the text is darkened so the text stays readable, and is only decoration.', 'enum' => [self::TEXT_ONLY, self::IMAGE_START, self::IMAGE_END, self::IMAGE_BACKGROUND], 'enumLabels' => ['text_only' => 'Only text', 'image_start' => 'Picture before the text', 'image_end' => 'Picture after the text', 'image_background' => 'Picture behind the text']],
                'media' => ['title' => 'Picture', 'description' => 'A picture from the media library. Not shown in the layout with only text.', 'type' => 'integer', 'format' => SchemaConstraints::FORMAT_IMAGE],
                'alt' => ['title' => 'Alternative text', 'description' => 'What the picture shows, for people who can\'t see it. Leave it empty only for a decorative picture.', 'type' => 'string', 'maxLength' => 1000],
                'decorative' => ['title' => 'The picture is only decoration: screen readers skip it', 'type' => 'boolean'],
                'buttons' => [
                    'title' => 'Buttons',
                    'type' => 'array',
                    'maxItems' => 2,
                    'items' => [
                        'title' => 'Button',
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text', 'url'],
                        'properties' => [
                            'text' => ['title' => 'Button text', 'description' => 'Say what happens, for example "Book a visit".', 'type' => 'string', 'minLength' => 1, 'maxLength' => 80, 'pattern' => '\\S'],
                            'url' => ['title' => 'Link address', 'description' => 'A page of this site, such as /contact, or a full address such as https://example.org.', 'type' => 'string', 'maxLength' => 2000, 'format' => SchemaConstraints::FORMAT_LINK],
                            'style' => ['title' => 'Style', 'description' => 'Only one button can be primary: the main thing to do.', 'enum' => ['primary', 'secondary'], 'enumLabels' => ['primary' => 'Primary', 'secondary' => 'Secondary']],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([], [BlockOption::Align, BlockOption::Background, BlockOption::Width, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $layout = self::layout($data);
        $level = ($data[PageTitle::FIELD] ?? false) === true ? 'h1' : 'h2';
        $lead = trim(Html::text($data, 'lead'));
        $text = '<div class="block-hero__text"><' . $level . ' class="block-hero__heading">' . Html::e(Html::text($data, 'heading')) . '</' . $level . '>'
            . ($lead === '' ? '' : '<p class="block-hero__lead">' . Html::e($lead) . '</p>')
            . ButtonList::html($data, 'block-hero__buttons') . '</div>';
        $background = $layout === self::IMAGE_BACKGROUND;
        $picture = $layout === self::TEXT_ONLY ? null : self::picture($background ? ['decorative' => true] + $data : $data, $context, $background);
        if ($picture === null) {
            return '<div class="block-hero block-hero--text-only">' . $text . '</div>';
        }

        return '<div class="block-hero block-hero--' . str_replace('_', '-', $layout) . '">'
            . ($background ? $picture . '<div class="block-hero__scrim"></div>' . $text : $text . $picture)
            . '</div>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $layout = self::layout($data);
        $picture = in_array($layout, [self::IMAGE_START, self::IMAGE_END], true) ? ImageBlock::markdown(['caption' => ''] + $data, $context) : '';

        return implode("\n\n", array_filter([
            (($data[PageTitle::FIELD] ?? false) === true ? '# ' : '## ') . Html::markdown(Html::text($data, 'heading')),
            Html::markdown(Html::text($data, 'lead')),
            $picture,
            ButtonList::markdown($data, $context),
        ], static fn (string $part): bool => $part !== ''));
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new ButtonsRule(), new HeroPictureRule()];
    }

    /**
     * The picture, loaded at once and first: it is usually the largest thing people see.
     *
     * @param array<string, mixed> $data
     */
    private static function picture(array $data, BlockContext $context, bool $background): ?string
    {
        $img = ImageBlock::img($data, $context, $background ? '100vw' : '(max-width: 60rem) 100vw, 36rem');

        return $img === null ? null : '<div class="block-hero__picture">' . str_replace(' loading="lazy" decoding="async"', ' loading="eager" fetchpriority="high"', $img) . '</div>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function layout(array $data): string
    {
        $layout = $data['layout'] ?? null;

        return in_array($layout, [self::IMAGE_START, self::IMAGE_END, self::IMAGE_BACKGROUND], true) ? $layout : self::TEXT_ONLY;
    }
}
