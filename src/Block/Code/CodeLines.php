<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Code;

use SightPress\Core\Block\Html;
use SightPress\Module\Block\CodeToken;
use SightPress\Module\Block\CodeTokenKind;

/**
 * Tokens as HTML, every one escaped: a `<span class="code-keyword">` for each kind that has a style of its own, and,
 * when lines are numbered or highlighted, a span for each line. Numbers are drawn by CSS from `data-line`, so they are
 * never copied; a highlighted line says so to screen readers, in a note the copy button leaves out.
 */
final class CodeLines
{
    private const array STYLED = [
        CodeTokenKind::Keyword->value, CodeTokenKind::Tag->value, CodeTokenKind::Type->value, CodeTokenKind::Name->value,
        CodeTokenKind::String->value, CodeTokenKind::Number->value, CodeTokenKind::Comment->value, CodeTokenKind::Attribute->value,
    ];

    /**
     * @param list<CodeToken> $tokens
     * @param array<int, true> $highlighted the highlighted lines, numbered as they are shown
     * @param string           $note        what a highlighted line says to screen readers
     */
    public static function html(array $tokens, bool $numbers, int $start, array $highlighted, string $note): string
    {
        if (!$numbers && $highlighted === []) {
            return implode('', array_map(self::token(...), $tokens));
        }
        $html = '';
        foreach (self::lines($tokens) as $index => $line) {
            $number = $start + $index;
            $marked = isset($highlighted[$number]);
            $html .= '<span class="block-code__line' . ($marked ? ' block-code__line--highlighted' : '') . '"' . ($numbers ? ' data-line="' . $number . '"' : '') . '>'
                . ($marked ? '<span class="visually-hidden" data-code-note>' . Html::e($note) . ' </span>' : '')
                . implode('', array_map(self::token(...), $line)) . "\n</span>";
        }

        return $html;
    }

    /**
     * The lines of `3-5,9`, at most as many as a code block can have.
     *
     * @return array<int, true>
     */
    public static function numbers(string $ranges): array
    {
        $numbers = [];
        foreach (explode(',', $ranges) as $range) {
            if (preg_match('/^\s*(\d{1,6})(?:\s*-\s*(\d{1,6}))?\s*$/', $range, $match) === 1) {
                for ($number = (int) $match[1]; $number <= (int) ($match[2] ?? $match[1]); $number++) {
                    $numbers[$number] = true;
                }
            }
        }

        return $numbers;
    }

    private static function token(CodeToken $token): string
    {
        $kind = $token->kind?->value;

        return in_array($kind, self::STYLED, true) ? '<span class="code-' . ($kind === CodeTokenKind::Tag->value ? CodeTokenKind::Keyword->value : $kind) . '">' . Html::e($token->text) . '</span>' : Html::e($token->text);
    }

    /**
     * The tokens of each line, without its line break; a break at the very end doesn't start another line.
     *
     * @param list<CodeToken> $tokens
     *
     * @return list<list<CodeToken>>
     */
    private static function lines(array $tokens): array
    {
        $lines = [[]];
        foreach ($tokens as $token) {
            foreach (explode("\n", $token->text) as $index => $text) {
                if ($index > 0) {
                    $lines[] = [];
                }
                if ($text !== '') {
                    $lines[array_key_last($lines)][] = new CodeToken($text, $token->kind);
                }
            }
        }
        if (count($lines) > 1 && $lines[array_key_last($lines)] === []) {
            array_pop($lines);
        }

        return $lines;
    }
}
