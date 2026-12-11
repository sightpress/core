<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Markdown;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node as DomNode;
use Dom\Text as DomText;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Template\Message;

/**
 * Rich text as Markdown for the Markdown editor (ADR-0095): writes the sanitiser's HTML as Markdown, keeping as HTML
 * what Markdown can't write (`lang`, `abbr`, colours, any element with attributes), and reads Markdown back into HTML
 * from `league/commonmark`'s node tree, never its HTML renderer. Only the core and table extensions are used, nesting
 * is limited, and only a fixed list of nodes is turned into HTML: pictures, horizontal lines and a level-1 heading are
 * reported, never passed through. What it gives back is still cleaned by the block checks when the page is saved.
 */
final class MarkdownText
{
    /** Deeper nesting of quotes and lists than this is read as text. */
    public const int MAX_NESTING = 16;

    /** Elements written as Markdown blocks when they have no attributes. */
    private const array BLOCKS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'div', 'hr', 'table', 'dl', 'figure', 'section'];

    private readonly MarkdownParser $parser;

    public function __construct()
    {
        // Only the parser is used: the HTML is built from its nodes, and raw HTML goes through the editor's allow-list
        // and sanitiser. The two renderer settings are the safe ones anyway, so a later render can't pass raw HTML or a
        // `javascript:` link through by mistake (H-1.2).
        $environment = new Environment(['max_nesting_level' => self::MAX_NESTING, 'max_delimiters_per_line' => 1000, 'html_input' => 'escape', 'allow_unsafe_links' => false]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $this->parser = new MarkdownParser($environment);
    }

    public function parse(string $markdown): Document
    {
        return $this->parser->parse($markdown);
    }

    /**
     * Rich text as Markdown: paragraphs, headings, lists, quotes, emphasis, links and code in Markdown, the rest as
     * HTML.
     */
    public function write(string $html): string
    {
        return implode("\n\n", $this->blocks(self::body($html), true));
    }

    /**
     * Inline rich text (a table cell) as one line of Markdown: a line break is `<br>` and a vertical bar `\|`.
     */
    public function writeInline(string $html): string
    {
        $body = self::body($html);
        $markdown = self::escapeStart(trim($this->inlines($body, true)));
        if (self::normalise($this->readInline($markdown, 1, null)[0]) === self::normalise($html)) {
            return $markdown;
        }

        return self::escapeStart(trim($this->inlines($body, true, true)));
    }

    /**
     * Plain text as Markdown that reads back as the same text (a heading, a column heading).
     */
    public static function plain(string $text, bool $cell = false): string
    {
        return self::escapeStart(self::escape(str_replace("\n", ' ', $text), $cell));
    }

    /**
     * Markdown as HTML.
     *
     * @param int          $line  the document line of the Markdown's first line
     * @param Message|null $block what the block is called in problems
     *
     * @return array{string, list<DocumentProblem>, list<Message>} the HTML, what is wrong, what was taken out
     */
    public function read(string $markdown, int $line, ?Message $block = null): array
    {
        $state = new MarkdownState($line - 1, $block);
        $html = '';
        foreach ($this->parse($markdown)->children() as $node) {
            $html .= $this->blockHtml($node, $state);
        }

        return [$html, $state->problems, $state->removed];
    }

    /**
     * The inline text of one table cell as HTML: what isn't inline is taken out with its text kept.
     *
     * @return array{string, list<Message>}
     */
    public function readInline(string $markdown, int $line, ?Message $block = null): array
    {
        $state = new MarkdownState($line - 1, $block);
        $parts = [];
        foreach ($this->parse($markdown)->children() as $node) {
            if ($node instanceof Paragraph) {
                $parts[] = $this->inlineHtml($node, $state);
                continue;
            }
            $state->took($node, new Message('only text, emphasis, links and code can go in a table cell; the rest was taken out with its text kept'));
            $parts[] = htmlspecialchars(self::text($node), ENT_NOQUOTES | ENT_HTML5);
        }

        return [implode('<br>', $parts), $state->removed];
    }

    /**
     * A heading's text: its words, without formatting.
     *
     * @return array{string, list<Message>}
     */
    public function readPlain(string $markdown, int $line, Message $block): array
    {
        $state = new MarkdownState($line - 1, $block);
        $text = '';
        foreach ($this->parse($markdown)->children() as $node) {
            $text .= self::text($node);
            if ((!$node instanceof Paragraph && !$node instanceof Heading) || !self::isPlain($node)) {
                $state->took($node, new Message('a heading is plain text, so its formatting was taken out'));
            }
        }

        return [trim($text), $state->removed];
    }

    /**
     * The HTML of a block-level node of the Markdown.
     */
    public function blockHtml(Node $node, MarkdownState $state, bool $tight = false): string
    {
        return match (true) {
            $node instanceof Paragraph => $tight ? $this->inlineHtml($node, $state) : '<p>' . $this->inlineHtml($node, $state) . '</p>',
            $node instanceof Heading => $this->heading($node, $state),
            $node instanceof ListBlock => $this->list($node, $state),
            $node instanceof BlockQuote => '<blockquote>' . $this->children($node, $state) . '</blockquote>',
            $node instanceof FencedCode, $node instanceof IndentedCode => '<pre><code>' . htmlspecialchars(rtrim($node->getLiteral(), "\n"), ENT_NOQUOTES | ENT_HTML5) . '</code></pre>',
            $node instanceof HtmlBlock => rtrim($node->getLiteral(), "\n"),
            $node instanceof Table => $state->problem($node, new Message('A table can’t be inside a text block. Move it after the text block’s end marker (:::), where it becomes a table block.')),
            default => $state->took($node, new Message('a horizontal line (---) was taken out: use a Divider block')),
        };
    }

    private function heading(Heading $node, MarkdownState $state): string
    {
        if ($node->getLevel() === 1) {
            return $state->problem($node, new Message('The page title is the only level-1 heading. Start a heading with ## to ###### instead of #.'));
        }

        return sprintf('<h%1$d>%2$s</h%1$d>', $node->getLevel(), $this->inlineHtml($node, $state));
    }

    private function list(ListBlock $node, MarkdownState $state): string
    {
        $data = $node->getListData();
        $ordered = $data->type === ListBlock::TYPE_ORDERED;
        $html = $ordered ? ((int) $data->start === 1 ? '<ol>' : sprintf('<ol start="%d">', (int) $data->start)) : '<ul>';
        foreach ($node->children() as $item) {
            $html .= '<li>';
            foreach ($item instanceof ListItem ? $item->children() : [] as $child) {
                $html .= $this->blockHtml($child, $state, $node->isTight());
            }
            $html .= '</li>';
        }

        return $html . ($ordered ? '</ol>' : '</ul>');
    }

    private function children(Node $node, MarkdownState $state): string
    {
        $html = '';
        foreach ($node->children() as $child) {
            $html .= $this->blockHtml($child, $state);
        }

        return $html;
    }

    private function inlineHtml(Node $node, MarkdownState $state): string
    {
        $html = '';
        foreach ($node->children() as $child) {
            $html .= match (true) {
                $child instanceof Text => htmlspecialchars($child->getLiteral(), ENT_NOQUOTES | ENT_HTML5),
                $child instanceof Strong => '<strong>' . $this->inlineHtml($child, $state) . '</strong>',
                $child instanceof Emphasis => '<em>' . $this->inlineHtml($child, $state) . '</em>',
                $child instanceof Code => '<code>' . htmlspecialchars($child->getLiteral(), ENT_NOQUOTES | ENT_HTML5) . '</code>',
                $child instanceof Link => $this->link($child, $state),
                $child instanceof HtmlInline => $child->getLiteral(),
                $child instanceof Newline => $child->getType() === Newline::HARDBREAK ? '<br>' : "\n",
                default => $state->took($node, new Message('a picture was taken out: pictures go in an Image block')),
            };
        }

        return $html;
    }

    private function link(Link $link, MarkdownState $state): string
    {
        if (($link->getTitle() ?? '') !== '') {
            $state->took($link, new Message('the title of a link was taken out: say where it goes in its words'));
        }

        return '<a href="' . htmlspecialchars($link->getUrl(), ENT_QUOTES | ENT_HTML5) . '">' . $this->inlineHtml($link, $state) . '</a>';
    }

    /**
     * The words of a node, without formatting.
     */
    public static function text(Node $node): string
    {
        if ($node instanceof Text || $node instanceof Code) {
            return $node->getLiteral();
        }
        if ($node instanceof Newline) {
            return ' ';
        }
        $text = '';
        foreach ($node->children() as $child) {
            $text .= self::text($child);
        }

        return $text;
    }

    /**
     * Whether a heading or paragraph has nothing but words in it.
     */
    public static function isPlain(Node $node): bool
    {
        foreach ($node->children() as $child) {
            if (!$child instanceof Text) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param bool $verify read each block back, and write it as HTML when that doesn't give the same HTML
     *
     * @return list<string> one Markdown block each
     */
    private function blocks(DomNode $parent, bool $verify = false): array
    {
        $blocks = [];
        $run = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Element && in_array($node->localName, self::BLOCKS, true)) {
                $blocks = [...$blocks, ...$this->run($run)];
                $run = [];
                $markdown = $this->block($node);
                $blocks[] = $verify && self::normalise($this->read($markdown, 1, null)[0]) !== self::normalise($node->outerHTML) ? self::raw($node) : $markdown;
                continue;
            }
            $run[] = $node;
        }

        return [...$blocks, ...$this->run($run)];
    }

    /**
     * Text and inline elements outside any paragraph, as a paragraph.
     *
     * @param list<DomNode> $nodes
     *
     * @return list<string>
     */
    private function run(array $nodes): array
    {
        $markdown = '';
        foreach ($nodes as $node) {
            $markdown .= $this->inlines(self::wrap($node), false);
        }

        return trim($markdown) === '' ? [] : [self::escapeStart(trim($markdown))];
    }

    /**
     * HTML as it is compared: whitespace between blocks left out, the rest as the parser serialises it.
     */
    private static function normalise(string $html): string
    {
        $body = self::body($html);
        $blank = [];
        foreach ($body->querySelectorAll('ul, ol, blockquote, li, body') as $parent) {
            foreach ($parent->childNodes as $child) {
                if ($child instanceof DomText && trim((string) $child->textContent) === '') {
                    $blank[] = $child;
                }
            }
        }
        foreach ($body->childNodes as $child) {
            if ($child instanceof DomText && trim((string) $child->textContent) === '') {
                $blank[] = $child;
            }
        }
        foreach ($blank as $child) {
            $child->remove();
        }

        return trim($body->innerHTML);
    }

    private function block(Element $element): string
    {
        $name = $element->localName;
        $plain = !$element->hasAttributes();
        if ($plain && $name === 'p' && trim((string) $element->textContent) !== '') {
            return self::escapeStart(trim($this->inlines($element, false)));
        }
        if ($plain && in_array($name, ['h2', 'h3', 'h4', 'h5', 'h6'], true) && trim((string) $element->textContent) !== '' && !str_contains((string) $element->textContent, "\n")) {
            $content = trim($this->inlines($element, false));

            return str_repeat('#', (int) $name[1]) . ' ' . (str_ends_with($content, '#') ? substr($content, 0, -1) . '\\#' : $content);
        }
        if (($plain || ($name === 'ol' && self::onlyStart($element))) && in_array($name, ['ul', 'ol'], true) && self::isList($element)) {
            return $this->writeList($element);
        }
        if ($plain && $name === 'blockquote' && self::hasElements($element)) {
            return implode("\n", array_map(static fn (string $line): string => $line === '' ? '>' : '> ' . $line, explode("\n", implode("\n\n", $this->blocks($element)))));
        }

        return self::raw($element);
    }

    private function writeList(Element $list): string
    {
        $ordered = $list->localName === 'ol';
        $number = $ordered && $list->hasAttribute('start') ? (int) $list->getAttribute('start') : 1;
        $items = [];
        $loose = false;
        foreach ($list->children as $item) {
            foreach ($item->children as $child) {
                $loose = $loose || (!in_array($child->localName, ['ul', 'ol'], true) && in_array($child->localName, self::BLOCKS, true));
            }
        }
        foreach ($list->children as $item) {
            $marker = $ordered ? $number++ . '. ' : '- ';
            $indent = str_repeat(' ', strlen($marker));
            $lines = explode("\n", implode($loose ? "\n\n" : "\n", $this->blocks($item)));
            $items[] = $marker . implode("\n", array_map(static fn (string $line, int $index): string => $index === 0 || $line === '' ? $line : $indent . $line, $lines, array_keys($lines)));
        }

        return implode($loose ? "\n\n" : "\n", $items);
    }

    /**
     * Inline content as Markdown.
     */
    private function inlines(DomNode $parent, bool $cell, bool $raw = false): string
    {
        $markdown = '';
        foreach ($parent->childNodes as $node) {
            $markdown .= match (true) {
                $node instanceof DomText => self::escape($cell ? str_replace("\n", ' ', (string) $node->textContent) : (string) $node->textContent, $cell),
                $node instanceof Element => $raw ? self::openTag($node) . (in_array($node->localName, ['br', 'wbr', 'img'], true) ? '' : $this->inlines($node, $cell, true) . '</' . $node->localName . '>') : $this->inline($node, $cell),
                default => '',
            };
        }

        return $markdown;
    }

    private function inline(Element $element, bool $cell): string
    {
        $name = $element->localName;
        $text = (string) $element->textContent;
        $attributes = $element->attributes->length;
        $trimmed = $text !== '' && trim($text) === $text;
        if ($name === 'br' && $attributes === 0) {
            return $cell ? '<br>' : "\\\n";
        }
        if (in_array($name, ['strong', 'em'], true) && $attributes === 0 && $trimmed) {
            $mark = $name === 'strong' ? '**' : '*';

            return $mark . $this->inlines($element, $cell) . $mark;
        }
        if ($name === 'code' && $attributes === 0 && $element->childElementCount === 0 && $text !== '' && !str_contains($text, "\n") && !($cell && str_contains($text, '|'))) {
            preg_match_all('/`+/', $text, $runs);
            $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
            $pad = str_starts_with($text, '`') || str_ends_with($text, '`') || ($text[0] === ' ' && str_ends_with($text, ' ')) ? ' ' : '';

            return $fence . $pad . $text . $pad . $fence;
        }
        if ($name === 'a' && $attributes === 1 && $element->hasAttribute('href') && $trimmed && preg_match('/^[^\s<>()\\\\]*$/', (string) $element->getAttribute('href')) === 1) {
            return '[' . $this->inlines($element, $cell) . '](' . $element->getAttribute('href') . ')';
        }
        if (in_array($name, ['br', 'wbr', 'img'], true)) {
            return self::openTag($element);
        }

        return self::openTag($element) . $this->inlines($element, $cell) . '</' . $name . '>';
    }

    private static function openTag(Element $element): string
    {
        $tag = '<' . $element->localName;
        foreach ($element->attributes as $attribute) {
            $tag .= ' ' . $attribute->name . '="' . htmlspecialchars($attribute->value, ENT_QUOTES | ENT_HTML5) . '"';
        }

        return $tag . '>';
    }

    /**
     * An element Markdown can't write, as an HTML block that ends where it ends: no empty line inside, and no line
     * that would read as a block marker.
     */
    private static function raw(Element $element): string
    {
        $html = $element->outerHTML;
        if ($element->localName !== 'pre') {
            $html = (string) preg_replace("/\n[ \t]*(?=\n)/", '', $html);
        }

        return (string) preg_replace('/^(\s*):/m', '$1&#58;', $html);
    }

    /**
     * Escapes what Markdown would read as formatting.
     */
    private static function escape(string $text, bool $cell): string
    {
        $text = (string) preg_replace('/([\\\\`*_\[\]<>&!])/', '\\\\$1', $text);

        return $cell ? str_replace('|', '\\|', $text) : $text;
    }

    /**
     * Escapes the start of each line that Markdown would read as a block of its own (a heading, a list, a quote, a
     * code block, a block marker) rather than as words.
     */
    private static function escapeStart(string $markdown): string
    {
        return (string) preg_replace_callback('/^([ \t]*)(#|>|[-+*](?=\s|$)|\d{1,9}(?=[.)](?:\s|$))|:|=+\s*$|-+\s*$|@ )/m', static fn (array $match): string => $match[1] . '\\' . $match[2], (string) preg_replace('/^[ \t]+/m', '', $markdown));
    }

    private static function body(string $html): Element
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR)->body ?? throw new \LogicException('An HTML document always has a body.');
    }

    private static function wrap(DomNode $node): DomNode
    {
        $fragment = $node->ownerDocument?->createDocumentFragment() ?? throw new \LogicException('A node from the parser is always in a document.');
        $fragment->appendChild($node->cloneNode(true));

        return $fragment;
    }

    private static function onlyStart(Element $element): bool
    {
        return $element->attributes->length === 1 && $element->hasAttribute('start') && preg_match('/^\d{1,9}$/', (string) $element->getAttribute('start')) === 1;
    }

    /**
     * Whether every child of a list is an item without attributes (empty text between them aside).
     */
    private static function isList(Element $list): bool
    {
        foreach ($list->childNodes as $node) {
            if ($node instanceof DomText && trim((string) $node->textContent) === '') {
                continue;
            }
            if (!$node instanceof Element || $node->localName !== 'li' || $node->hasAttributes() || trim((string) $node->textContent) === '') {
                return false;
            }
        }

        return $list->childElementCount > 0;
    }

    private static function hasElements(Element $element): bool
    {
        return $element->childElementCount > 0 && trim((string) $element->textContent) !== '';
    }
}
