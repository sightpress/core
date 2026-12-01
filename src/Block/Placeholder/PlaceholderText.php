<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Placeholder;

use Closure;

/**
 * The syntax of placeholders in text: `{{ site.name }}`, or with a fallback `{{ site.phone | "call us" }}`. No
 * expressions, filters or loops. Anything else in double braces that starts like a name counts as a placeholder that
 * is written wrong; the rest (`{{ 1 + 2 }}`) is text.
 */
final class PlaceholderText
{
    private const string VALID = '/\{\{\s*([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*)\s*(?:\|\s*"([^"<>{}\r\n]*)"\s*)?\}\}/u';

    private const string MEANT = '/\{\{\s*[a-z][a-z0-9_.-]*\s*(?:\|[^{}]*)?\}\}/iu';

    /**
     * @return list<array{text: string, name: string, fallback: ?string}> in order
     */
    public static function find(string $text): array
    {
        preg_match_all(self::VALID, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_map(static fn (array $match): array => ['text' => (string) $match[0], 'name' => (string) ($match[1] ?? ''), 'fallback' => $match[2] ?? null], $matches);
    }

    /**
     * What looks like a placeholder but isn't written like one, as it is written.
     *
     * @return list<string>
     */
    public static function malformed(string $text): array
    {
        preg_match_all(self::MEANT, (string) preg_replace(self::VALID, '', $text), $matches);

        return $matches[0];
    }

    /**
     * @param Closure(string $name, ?string $fallback, string $text, int $offset): string $value
     */
    public static function replace(string $text, Closure $value): string
    {
        return (string) preg_replace_callback(
            self::VALID,
            static fn (array $match): string => $value($match[1][0] ?? '', $match[2][0] ?? null, $match[0][0] ?? '', $match[0][1]),
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );
    }
}
