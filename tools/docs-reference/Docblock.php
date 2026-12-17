<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

/**
 * Reads the parts of a docblock the reference shows.
 */
final class Docblock
{
    /**
     * The first sentence of a docblock, on one line, without tags; `{@see X}` becomes `X` in code.
     */
    public static function summary(string|false $doc): string
    {
        $text = self::text($doc);
        // A sentence ends at a full stop, but not one of an abbreviation such as "e.g." or "Art. 6".
        if (preg_match('/^(.+?(?<!\bArt)(?<!\be\.g)(?<!\bi\.e)[.!?])(\s|$)/u', $text, $match) === 1) {
            return $match[1];
        }

        return $text;
    }

    /**
     * The description of each `@param`, by name without the `$`.
     *
     * @return array<string, string>
     */
    public static function params(string|false $doc): array
    {
        if ($doc === false) {
            return [];
        }
        $params = [];
        $current = null;
        foreach (self::lines($doc) as $line) {
            if (preg_match('/^@param\s+\S+\s+\$(\w+)\s*(.*)$/', $line, $match) === 1) {
                $current = $match[1];
                $params[$current] = $match[2];
            } elseif (str_starts_with($line, '@')) {
                $current = null;
            } elseif ($current !== null && $line !== '') {
                $params[$current] .= ' ' . $line;
            }
        }

        return array_map(static fn (string $text): string => self::see(trim($text)), $params);
    }

    private static function text(string|false $doc): string
    {
        if ($doc === false) {
            return '';
        }
        $lines = [];
        foreach (self::lines($doc) as $line) {
            if (str_starts_with($line, '@')) {
                break;
            }
            $lines[] = $line;
        }

        return self::see(trim(preg_replace('/\s+/', ' ', implode(' ', $lines)) ?? ''));
    }

    private static function see(string $text): string
    {
        return preg_replace('/\{@see\s+([^}]+)\}/', '`$1`', $text) ?? $text;
    }

    /**
     * @return list<string>
     */
    private static function lines(string $doc): array
    {
        $lines = [];
        $split = preg_split('/\R/', $doc);
        foreach ($split === false ? [] : $split as $line) {
            $lines[] = trim(preg_replace('#^\s*(/\*\*|\*/|\*)#', '', $line) ?? '');
        }

        return $lines;
    }
}
