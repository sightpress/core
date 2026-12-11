<?php

declare(strict_types=1);

namespace SightPress\Core\Block;

/**
 * Escaping for block HTML.
 */
final class Html
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * A URL for an `href` or a `src`, escaped; `''` when its scheme isn't `https`, `http`, `mailto` or `tel`, so that a
     * `javascript:` or `data:` address never runs. The block schema refuses those already: this is a second check.
     * Browsers ignore spaces and control characters in a scheme, so the check does too.
     *
     * @psalm-taint-escape url_scheme
     */
    public static function url(mixed $value): string
    {
        $url = is_scalar($value) ? (string) $value : '';
        $scheme = preg_match('/^([a-z][a-z0-9+.-]*):/i', (string) preg_replace('/[\x00-\x20]+/', '', $url), $match) === 1
            ? strtolower($match[1])
            : null;

        return $scheme === null || in_array($scheme, ['https', 'http', 'mailto', 'tel'], true) ? self::e($url) : '';
    }

    /**
     * The value when it is one of the choices, otherwise the default: always one of the block type's own strings, never
     * the stored one.
     *
     * @param list<string> $choices
     */
    public static function choice(mixed $value, array $choices, string $default): string
    {
        $index = array_search($value, $choices, true);

        return $index === false ? $default : $choices[$index];
    }

    /**
     * A string from block data, or `''`.
     *
     * @param array<string, mixed> $data
     */
    public static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * The rich text of a block, as HTML: RichTextSanitizer cleaned it when the block was saved, so it is output as it
     * is (`''` when there is none).
     *
     * @param array<string, mixed> $data
     *
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function richText(array $data, string $key): string
    {
        return self::text($data, $key);
    }

    /**
     * The objects in a list of block data.
     *
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    public static function items(array $data, string $key): array
    {
        /** @var list<array<string, mixed>> */
        return array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], is_array(...)));
    }

    /**
     * An address as it goes between the brackets of a Markdown link.
     */
    public static function markdownUrl(string $url): string
    {
        return str_replace([' ', ')'], ['%20', '%29'], $url);
    }

    /**
     * Plain text as HTML paragraphs: a blank line starts a paragraph, a single line break stays a line break.
     */
    public static function paragraphs(string $text): string
    {
        $html = '';
        foreach (self::split($text) as $paragraph) {
            $lines = preg_split('/\R/u', $paragraph);
            $html .= '<p>' . implode('<br>', array_map(self::e(...), is_array($lines) ? $lines : [$paragraph])) . '</p>';
        }

        return $html;
    }

    /**
     * Plain text as Markdown paragraphs, escaped.
     */
    public static function markdownParagraphs(string $text): string
    {
        return implode("\n\n", array_map(self::markdown(...), self::split($text)));
    }

    /**
     * @return list<string> the non-empty paragraphs of plain text
     */
    private static function split(string $text): array
    {
        $paragraphs = preg_split('/\R[ \t]*\R\s*/u', trim($text));
        $paragraphs = is_array($paragraphs) ? $paragraphs : [$text];

        return array_values(array_filter(array_map('trim', $paragraphs), static fn (string $paragraph): bool => $paragraph !== ''));
    }

    /**
     * Markdown text with the characters that would format it escaped.
     */
    public static function markdown(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_\[\]<>#])/', '\\\\$1', trim((string) preg_replace('/\s+/', ' ', $text)));
    }
}
