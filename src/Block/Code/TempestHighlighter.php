<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Code;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use SightPress\Module\Block\CodeHighlighter;
use SightPress\Module\Block\CodeToken;
use SightPress\Module\Block\CodeTokenKind;
use Tempest\Highlight\Highlighter;

/**
 * Core's highlighter: `tempest/highlight` behind the module contract's shapes (ADR-0079), so nothing else knows the
 * library. It returns HTML; only its text and classes are read, never printed. Code that holds the library's own marks
 * (such as `{: … :}`) comes back changed, which the catalogue notices and shows as plain text.
 */
final class TempestHighlighter implements CodeHighlighter
{
    /** The library's classes => what they are. The others (its own marks, injections) stay plain. */
    private const array KINDS = [
        'hl-keyword' => CodeTokenKind::Keyword,
        'hl-operator' => CodeTokenKind::Operator,
        'hl-type' => CodeTokenKind::Type,
        'hl-generic' => CodeTokenKind::Type,
        'hl-value' => CodeTokenKind::String,
        'hl-literal' => CodeTokenKind::Keyword,
        'hl-number' => CodeTokenKind::Number,
        'hl-variable' => CodeTokenKind::Variable,
        'hl-property' => CodeTokenKind::Name,
        'hl-attribute' => CodeTokenKind::Attribute,
        'hl-comment' => CodeTokenKind::Comment,
    ];

    private readonly Highlighter $highlighter;

    public function __construct()
    {
        $this->highlighter = new Highlighter();
    }

    public function highlight(string $code, string $language): iterable
    {
        $html = $this->highlighter->parse($code, $language);
        // A line break right after <pre> isn't text in HTML, so a mark keeps the code's first one.
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body><pre>.' . $html . '</pre></body></html>', LIBXML_NOERROR);
        $pre = $document->querySelector('pre');
        $tokens = $pre === null ? [] : self::tokens($pre, null);
        if ($tokens !== []) {
            $first = substr($tokens[0]->text, 1);
            array_splice($tokens, 0, 1, $first === '' ? [] : [new CodeToken($first, $tokens[0]->kind)]);
        }

        return $tokens;
    }

    /**
     * @return list<CodeToken>
     */
    private static function tokens(Node $parent, ?CodeTokenKind $kind): array
    {
        $tokens = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text && $node->data !== '') {
                $tokens[] = new CodeToken($node->data, $kind);
            } elseif ($node instanceof Element) {
                $tokens = [...$tokens, ...self::tokens($node, self::KINDS[$node->getAttribute('class') ?? ''] ?? $kind)];
            }
        }

        return $tokens;
    }
}
