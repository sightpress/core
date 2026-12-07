<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\Rule\ImageAltRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Block\SiteBlockContext;
use SightPress\Core\Template\ImageAttributes;
use SightPress\Core\Template\ImageLoading;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;
use SightPress\Module\Block\BlockVariant;

/**
 * A picture from the media library with its alt text (or marked as decorative) and an optional caption. The browser
 * gets every smaller copy to choose from, and the size, so the page doesn't jump while it loads; only the page's main
 * picture loads at once (ADR-0099).
 */
final class ImageBlock implements StyledBlockType
{
    public function name(): string
    {
        return 'image';
    }

    public function label(): string
    {
        return 'Image';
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
            'required' => ['media'],
            'properties' => [
                'media' => ['title' => 'Image', 'description' => 'A picture from the media library.', 'type' => 'integer', 'format' => SchemaConstraints::FORMAT_IMAGE],
                'alt' => ['title' => 'Alternative text', 'description' => 'What the picture shows, for people who can\'t see it. Leave it empty only for a decorative picture.', 'type' => 'string', 'maxLength' => 1000],
                'decorative' => ['title' => 'The picture is only decoration: screen readers skip it', 'type' => 'boolean'],
                'caption' => ['title' => 'Caption', 'description' => 'Shown under the picture, for everyone.', 'type' => 'string', 'maxLength' => 2000],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([new BlockVariant('plain', 'Plain'), new BlockVariant('rounded', 'Rounded corners'), new BlockVariant('bordered', 'With a border')], [BlockOption::Width, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $img = self::img($data, $context, self::sizes($context));
        if ($img === null) {
            return '';
        }
        $caption = trim(Html::text($data, 'caption'));

        return '<figure class="block-image">' . $img
            . ($caption === '' ? '' : '<figcaption>' . Html::e($caption) . '</figcaption>')
            . '</figure>';
    }

    /**
     * The `<img>` for picture data (`media`, `alt`, `decorative`), or null when the file can't be shown. On a site,
     * only published pictures are shown, with every smaller copy, their size and when they load (ADR-0099): the
     * page's main picture at once and first, the others when the reader scrolls near them.
     *
     * @param array<string, mixed> $data
     * @param string               $sizes how wide the picture is shown ({@see sizes()})
     * @param bool                 $hero  a hero's picture, which opens the page: never lazy near the top
     */
    public static function img(array $data, BlockContext $context, string $sizes, bool $hero = false): ?string
    {
        $id = $data['media'] ?? null;
        if (!is_int($id)) {
            return null;
        }
        $image = $context instanceof SiteBlockContext ? $context->image($id) : null;
        $src = $context instanceof SiteBlockContext ? ($image['src'] ?? null) : $context->mediaUrl((string) $id);
        if ($src === null) {
            return null;
        }
        $loading = $context instanceof SiteBlockContext ? $context->imageLoading($hero) : ($hero ? ImageLoading::Priority : ImageLoading::Lazy);

        return '<img ' . ImageAttributes::html($src, $image['width'] ?? null, $image['height'] ?? null, $loading, $image['srcset'] ?? '', $sizes, self::alt($data)) . '>';
    }

    /**
     * How wide a picture is shown, as `sizes`: the whole window on small screens, else the block's width (the
     * {@see BlockOption::Width} choice): the text column (50rem in the default theme), the page (up to 72rem) or the
     * window. A picture beside a hero's text is half of that, once there is room for the two side by side. These
     * are upper bounds, so the browser never picks a copy too small to be sharp, except beside a hero's text in the
     * text column: shown at most 24rem wide there, it says 20rem, so the 320-pixel copy is taken instead of the
     * 640-pixel one. That copy is at most a fifth smaller than shown (sharp enough: Lighthouse accepts a quarter)
     * and less than half the bytes.
     */
    public static function sizes(BlockContext $context, bool $half = false): string
    {
        $width = $context instanceof SiteBlockContext ? $context->blockWidth() : null;

        return match ($width) {
            'full' => $half ? '(max-width: 40rem) 100vw, 50vw' : '100vw',
            'wide' => $half ? '(max-width: 40rem) 100vw, (max-width: 74rem) 50vw, 36rem' : '(max-width: 74rem) 100vw, 72rem',
            default => $half ? '(max-width: 40rem) 100vw, (max-width: 52rem) 50vw, 20rem' : '(max-width: 52rem) 100vw, 50rem',
        };
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        return self::markdown($data, $context);
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return self::imageObject($data, $context);
    }

    /**
     * Markdown for picture data: the image with its alt text, and the caption.
     *
     * @param array<string, mixed> $data
     */
    public static function markdown(array $data, BlockContext $context): string
    {
        $id = $data['media'] ?? null;
        $url = is_int($id) ? $context->mediaUrl((string) $id) : null;
        if ($url === null) {
            return '';
        }
        $caption = trim(Html::text($data, 'caption'));
        $alt = self::alt($data);
        $image = $alt === '' ? '' : '![' . Html::markdown($alt) . '](' . $url . ')';

        return trim($image . ($caption === '' ? '' : "\n\n_" . Html::markdown($caption) . '_'));
    }

    /**
     * A schema.org `ImageObject` for picture data with alt text, or null.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null
     */
    public static function imageObject(array $data, BlockContext $context): ?array
    {
        $id = $data['media'] ?? null;
        $url = is_int($id) ? $context->mediaUrl((string) $id) : null;
        $alt = self::alt($data);
        if ($url === null || $alt === '') {
            return null;
        }
        $node = ['@type' => 'ImageObject', 'contentUrl' => $url, 'description' => $alt];
        $caption = trim(Html::text($data, 'caption'));
        if ($caption !== '') {
            $node['caption'] = $caption;
        }

        return $node;
    }

    public function a11yRules(): array
    {
        return [new ImageAltRule()];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function alt(array $data): string
    {
        return ($data['decorative'] ?? false) === true ? '' : trim(Html::text($data, 'alt'));
    }
}
