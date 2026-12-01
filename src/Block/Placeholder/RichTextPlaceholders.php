<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Placeholder;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Placeholders in rich text: in its words and its links' addresses, never inside `<code>`, `<pre>` or `<kbd>`, where
 * double braces are something to read. Values go into the document as text, so they can't become markup.
 */
final class RichTextPlaceholders
{
    private const array LITERAL = ['code', 'pre', 'kbd'];

    /**
     * @param Closure(string): string $text
     * @param Closure(string): string $link
     */
    public static function map(string $html, Closure $text, Closure $link): string
    {
        $body = self::body($html);
        foreach ($body === null ? [] : self::parts($body) as $part) {
            if ($part instanceof Text) {
                $part->data = $text($part->data);
            } else {
                $part->setAttribute('href', $link(rawurldecode((string) $part->getAttribute('href'))));
            }
        }

        return $body === null ? $html : $body->innerHTML;
    }

    /**
     * The words and links placeholders are looked for in, one per line.
     */
    public static function words(string $html): string
    {
        $body = self::body($html);

        return implode("\n", array_map(
            static fn (Text|Element $part): string => $part instanceof Text ? $part->data : rawurldecode((string) $part->getAttribute('href')),
            $body === null ? [] : self::parts($body),
        ));
    }

    /**
     * Cleans rich text without losing its placeholders: they are kept out of the cleaner's way behind words it can't
     * change, then put back, escaped for where they are.
     *
     * @param Closure(string): string $clean
     */
    public static function clean(string $html, Closure $clean): string
    {
        $key = 'sp' . bin2hex(random_bytes(8));
        $kept = [];
        $html = (string) preg_replace_callback('/\{\{[^{}<>]*\}\}/u', static function (array $match) use ($key, &$kept): string {
            $kept[] = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5);

            return $key . (count($kept) - 1) . 'x';
        }, $html);
        $back = static fn (string $text, int $quotes): string => (string) preg_replace_callback(
            '/' . $key . '(\d+)x/',
            static fn (array $match): string => htmlspecialchars($kept[(int) $match[1]] ?? '', $quotes | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
            $text,
        );
        $cleaned = (string) preg_replace_callback('/<[^>]*>/', static fn (array $tag): string => $back($tag[0], ENT_QUOTES), $clean($html));

        return $back($cleaned, ENT_NOQUOTES);
    }

    private static function body(string $html): ?Element
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR)->body;
    }

    /**
     * @return list<Text|Element> the texts and links that hold double braces
     */
    private static function parts(Node $parent): array
    {
        $parts = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text && str_contains($node->data, '{{')) {
                $parts[] = $node;
            } elseif ($node instanceof Element && !in_array($node->localName, self::LITERAL, true)) {
                if (str_contains(rawurldecode((string) $node->getAttribute('href')), '{{')) {
                    $parts[] = $node;
                }
                $parts = [...$parts, ...self::parts($node)];
            }
        }

        return $parts;
    }
}
