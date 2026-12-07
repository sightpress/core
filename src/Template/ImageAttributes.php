<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use InvalidArgumentException;

/**
 * The attributes of an `<img>` (ADR-0099): the address, every smaller copy with `srcset` and how wide the picture is
 * shown with `sizes`, so the browser fetches the smallest copy that is sharp enough; `width` and `height`, so the
 * browser keeps the picture's place and nothing moves while it loads; the alt text; and when it loads
 * ({@see ImageLoading}). Blocks build their pictures with it, and themes with the Twig function
 * `image_attributes(image, options)` ({@see forTemplate()}), so every picture of a site is written the same way.
 */
final readonly class ImageAttributes
{
    /** How wide a picture is shown when nobody says: the whole window, the safe upper bound. */
    public const string DEFAULT_SIZES = '100vw';

    /**
     * @param string  $srcset the smaller copies with their widths (`… 320w, … 640w`), or `''`; `sizes` is only
     *                        written with them
     * @param string  $sizes  how wide the picture is shown, for example `(max-width: 40rem) 100vw, 25rem`
     * @param ?string $alt    the alt text (`''` for decoration); null leaves the attribute to the caller
     */
    public static function html(
        string $src,
        ?int $width,
        ?int $height,
        ImageLoading $loading,
        string $srcset = '',
        string $sizes = self::DEFAULT_SIZES,
        ?string $alt = null,
    ): string {
        $html = 'src="' . self::e($src) . '"';
        if ($srcset !== '') {
            $html .= ' srcset="' . self::e($srcset) . '" sizes="' . self::e($sizes) . '"';
        }
        if ($width !== null && $height !== null && $width > 0 && $height > 0) {
            $html .= sprintf(' width="%d" height="%d"', $width, $height);
        }
        if ($alt !== null) {
            $html .= ' alt="' . self::e($alt) . '"';
        }

        return $html . ' ' . $loading->attributes();
    }

    /**
     * The Twig function `image_attributes(image, options)`:
     *
     *     <img class="logo" {{ image_attributes(branding_logo, {loading: 'eager'}) }}>
     *
     * `image` is a mapping with `url` (or `src`), and optionally `width`, `height`, `srcset` and `alt`, for example
     * `branding_logo`. Options: `loading` is `lazy` (the default), `eager` or `priority` (the page's main picture);
     * `sizes` says how wide the picture is shown when it has a `srcset` (default `100vw`); `alt` replaces the
     * picture's own alt text.
     *
     * @param array<string, mixed> $options
     *
     * @throws InvalidArgumentException when the picture has no address or an option is wrong, so a theme author sees
     *                                  the mistake in the preview instead of a broken picture
     */
    public static function forTemplate(mixed $image, array $options = []): string
    {
        $image = is_array($image) ? $image : [];
        $src = $image['url'] ?? $image['src'] ?? null;
        if (!is_string($src) || $src === '') {
            throw new InvalidArgumentException('image_attributes() needs a picture with a "url", for example image_attributes(branding_logo).');
        }
        $loading = ImageLoading::tryFrom(is_string($options['loading'] ?? null) ? $options['loading'] : ImageLoading::Lazy->value)
            ?? throw new InvalidArgumentException('The "loading" option of image_attributes() is "lazy", "eager" or "priority".');
        $sizes = $options['sizes'] ?? self::DEFAULT_SIZES;
        if (!is_string($sizes) || $sizes === '') {
            throw new InvalidArgumentException('The "sizes" option of image_attributes() is a text, for example "(max-width: 40rem) 100vw, 20rem".');
        }
        $alt = $options['alt'] ?? $image['alt'] ?? null;

        return self::html(
            $src,
            self::pixels($image['width'] ?? null),
            self::pixels($image['height'] ?? null),
            $loading,
            is_string($image['srcset'] ?? null) ? $image['srcset'] : '',
            $sizes,
            is_scalar($alt) ? (string) $alt : null,
        );
    }

    private static function pixels(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
