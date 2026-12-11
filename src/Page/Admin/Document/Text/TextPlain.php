<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Text;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Rich text as plain text for the text-only editor (page-editors.md, *Text only is a convenience editor*): paragraphs
 * separated by an empty line, `- ` and `1. ` lists, links as `words <address>`; every other format is left out. Read
 * back, a link's words are the words before its address in the same part of the sentence (since the last `.`, `,`,
 * `;`, `:`, `!`, `?`, bracket or link).
 *
 * Escaping: a line that would read as a marker, a list item or a heading starts with `\`; `\<` is a `<` that isn't a
 * link; `\\` is a backslash. In a table cell, a line break is `\n` and a bar `\|`.
 */
final class TextPlain
{
    /**
     * Rich text as plain text.
     */
    public static function write(string $html): string
    {
        $blocks = [];
        foreach (self::body($html)->childNodes as $node) {
            $blocks = [...$blocks, ...self::block($node)];
        }

        return implode("\n\n", array_filter($blocks, static fn (string $block): bool => $block !== ''));
    }

    /**
     * A table cell's inline rich text as one line: line breaks as `\n`, bars as `\|`.
     */
    public static function writeCell(string $html): string
    {
        return str_replace(["\n", '|'], ['\\n', '\\|'], self::inline(self::body($html), true));
    }

    /**
     * Plain text as rich text: paragraphs, lists and links.
     */
    public static function read(string $text): string
    {
        $html = '';
        foreach (explode("\n\n", (string) preg_replace('/\n[ \t]*\n/', "\n\n", trim($text))) as $paragraph) {
            $lines = explode("\n", trim($paragraph));
            if ($lines === [''] || trim($paragraph) === '') {
                continue;
            }
            if (array_all($lines, static fn (string $line): bool => preg_match('/^- /', $line) === 1)) {
                $html .= '<ul>' . implode('', array_map(static fn (string $line): string => '<li>' . self::inlineHtml(substr($line, 2)) . '</li>', $lines)) . '</ul>';
                continue;
            }
            if (preg_match('/^(\d{1,9})\. /', $lines[0], $start) === 1 && array_all($lines, static fn (string $line): bool => preg_match('/^\d{1,9}\. /', $line) === 1)) {
                $html .= ((int) $start[1] === 1 ? '<ol>' : sprintf('<ol start="%d">', (int) $start[1])) . implode('', array_map(static fn (string $line): string => '<li>' . self::inlineHtml((string) preg_replace('/^\d{1,9}\. /', '', $line)) . '</li>', $lines)) . '</ol>';
                continue;
            }
            $html .= '<p>' . implode('<br>', array_map(self::inlineHtml(...), $lines)) . '</p>';
        }

        return $html;
    }

    /**
     * A table cell's plain text as inline rich text.
     */
    public static function readCell(string $text): string
    {
        return implode('<br>', array_map(self::inlineHtml(...), explode("\n", (string) preg_replace_callback('/\\\\(.)/s', static fn (array $match): string => match ($match[1]) {
            'n' => "\n",
            '|' => '|',
            default => $match[0],
        }, $text))));
    }

    /**
     * @return list<string>
     */
    private static function block(Node $node): array
    {
        if ($node instanceof Element && in_array($node->localName, ['ul', 'ol'], true)) {
            $number = $node->localName === 'ol' && $node->hasAttribute('start') ? (int) $node->getAttribute('start') : 1;
            $items = [];
            foreach ($node->children as $item) {
                $marker = $node->localName === 'ol' ? $number++ . '. ' : '- ';
                $items[] = $marker . str_replace("\n", ' ', self::inline($item, false));
            }

            return [implode("\n", $items)];
        }
        if ($node instanceof Element && in_array($node->localName, ['p', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'div', 'figure', 'section'], true)) {
            $inside = array_filter(iterator_to_array($node->children), static fn (Element $child): bool => in_array($child->localName, ['p', 'ul', 'ol', 'blockquote', 'div'], true));
            if ($inside !== []) {
                $blocks = [];
                foreach ($node->childNodes as $child) {
                    $blocks = [...$blocks, ...self::block($child)];
                }

                return $blocks;
            }

            return [self::escapeStart(trim(self::inline($node, false)))];
        }

        return [self::escapeStart(trim(self::inline(self::fragment($node), false)))];
    }

    private static function inline(Node $parent, bool $cell): string
    {
        $text = '';
        foreach ($parent->childNodes as $node) {
            $text .= match (true) {
                $node instanceof Text => self::escape($cell ? (string) $node->textContent : (string) preg_replace('/\s*\n\s*/', ' ', (string) $node->textContent)),
                $node instanceof Element && $node->localName === 'br' => "\n",
                $node instanceof Element && $node->localName === 'a' && $node->hasAttribute('href') => trim(self::inline($node, $cell)) . ' <' . str_replace(['>', ' '], ['%3E', '%20'], (string) $node->getAttribute('href')) . '>',
                $node instanceof Element => self::inline($node, $cell),
                default => '',
            };
        }

        return $text;
    }

    /**
     * One line of plain text as inline HTML: words, and links written `words <address>`.
     */
    private static function inlineHtml(string $line): string
    {
        $html = '';
        $parts = array_map(strval(...), (array) preg_split('/(?<!\\\\)<([^\s<>]+)>/', $line, -1, PREG_SPLIT_DELIM_CAPTURE));
        for ($at = 0; $at < count($parts); $at += 2) {
            $words = self::unescape($parts[$at]);
            $address = $parts[$at + 1] ?? null;
            if ($address === null) {
                $html .= htmlspecialchars($words, ENT_NOQUOTES | ENT_HTML5);
                continue;
            }
            preg_match('/^(.*?(?:[.,;:!?()]\s*|^))([^.,;:!?()]*?)\s*$/su', $words, $split);
            $before = $split[1] ?? '';
            $link = trim($split[2] ?? '');
            // Rich text for a block: RichTextSanitizer removes any link that isn't https, http, mailto, tel or a path before it is kept.
            /** @psalm-suppress TaintedInput */
            $html .= htmlspecialchars($before, ENT_NOQUOTES | ENT_HTML5) . '<a href="' . htmlspecialchars($address, ENT_QUOTES | ENT_HTML5) . '">' . htmlspecialchars($link === '' ? $address : $link, ENT_NOQUOTES | ENT_HTML5) . '</a>';
        }

        return $html;
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '<'], ['\\\\', '\\<'], $text);
    }

    private static function unescape(string $text): string
    {
        return (string) preg_replace('/\\\\([\\\\<\[\-#0-9])/', '$1', $text);
    }

    /**
     * Escapes the start of lines that would read as a marker or a list item.
     */
    private static function escapeStart(string $text): string
    {
        return (string) preg_replace('/^(\[|- |\d{1,9}\. )/m', '\\\\$1', $text);
    }

    private static function body(string $html): Element
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR)->body ?? throw new \LogicException('An HTML document always has a body.');
    }

    private static function fragment(Node $node): Node
    {
        $fragment = $node->ownerDocument?->createDocumentFragment() ?? throw new \LogicException('A node from the parser is always in a document.');
        $fragment->appendChild($node->cloneNode(true));

        return $fragment;
    }
}
