<?php

declare(strict_types=1);

namespace SightPress\Core\Block\RichText;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Cleans rich text with an allow-list before it is stored (ADR-0005): paragraphs, line breaks, emphasis, links,
 * lists, headings h2–h6, quotes, code, abbreviations, `lang` / `dir` on any of them (WCAG 3.1.2) and hex text
 * colours ({@see StyleSanitizer}). Scripts, event handlers, iframes, forms, images (use an image block) and any
 * other element or attribute are removed; layout wrappers such as `div` and an `h1` (the page title is the only one)
 * are taken away but their text is kept. Links may use `https`, `http`, `mailto`, `tel` or a path on the site.
 *
 * Inline rich text (a table cell, ADR-0093) keeps only the elements that sit inside a line: paragraphs, lists,
 * headings, quotes and table parts are taken away with their text kept, and where one started or ended a line break
 * takes its place, so two paragraphs don't run into one word (and a space where a pasted table cell ended).
 */
final readonly class RichTextSanitizer
{
    public const int MAX_LENGTH = 100_000;

    /** Elements that stay inside a line, with their attributes. */
    private const array INLINE = [
        'br' => [], 'strong' => [], 'em' => [], 'b' => [], 'i' => [], 's' => [], 'sub' => [], 'sup' => [],
        'mark' => ['style'], 'span' => ['style'], 'small' => [], 'q' => ['cite'], 'cite' => [], 'abbr' => ['title'],
        'code' => [], 'kbd' => [], 'a' => ['href', 'hreflang'],
    ];

    /** Elements that make blocks of text. */
    private const array BLOCKS = [
        'p' => [], 'pre' => [], 'blockquote' => ['cite'], 'hr' => [],
        'ul' => [], 'ol' => ['start', 'reversed'], 'li' => [], 'dl' => [], 'dt' => [], 'dd' => [],
        'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
    ];

    /** Not allowed, but their text is kept (pasted from other editors). */
    private const array UNWRAPPED = [
        'h1', 'div', 'section', 'article', 'header', 'footer', 'aside', 'main', 'figure', 'figcaption', 'u', 'font',
        'center', 'address', 'big', 'tt', 'label',
    ];

    /** Also unwrapped in inline rich text: a table pasted into a cell keeps its words. */
    private const array TABLE_PARTS = ['table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col'];

    /** Where one of these starts or ends, inline rich text gets a line break. */
    private const string LINE_BREAKS = '~</?(?:p|pre|blockquote|ul|ol|dl|li|dt|dd|h[1-6]|div|section|article|header|footer|aside|main|figure|figcaption|address|center)\b[^>]*>|<hr\b[^>]*>~i';

    /**
     * Where a table cell or caption ends, a space, so pasted cells don't run into one word (a line break would be
     * moved out of the table by the HTML parser).
     */
    private const string CELL_ENDS = '~</(?:t[dh]|caption)\s*>~i';

    private HtmlSanitizer $sanitizer;

    private HtmlSanitizer $inline;

    public function __construct()
    {
        $config = new HtmlSanitizerConfig()
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->withAttributeSanitizer(new StyleSanitizer())
            ->withMaxInputLength(self::MAX_LENGTH);
        $inline = $config;
        foreach (self::INLINE as $element => $attributes) {
            $config = $config->allowElement($element, [...$attributes, 'lang', 'dir']);
            $inline = $inline->allowElement($element, [...$attributes, 'lang', 'dir']);
        }
        foreach (self::BLOCKS as $element => $attributes) {
            $config = $config->allowElement($element, [...$attributes, 'lang', 'dir']);
            $inline = $element === 'hr' ? $inline : $inline->blockElement($element);
        }
        foreach (self::UNWRAPPED as $element) {
            $config = $config->blockElement($element);
            $inline = $inline->blockElement($element);
        }
        foreach (self::TABLE_PARTS as $element) {
            $inline = $inline->blockElement($element);
        }
        $this->sanitizer = new HtmlSanitizer($config);
        $this->inline = new HtmlSanitizer($inline);
    }

    public function sanitize(string $html): string
    {
        return trim($this->sanitizer->sanitize($html));
    }

    /**
     * Inline rich text: only what stays inside a line (`format: inline`).
     */
    public function sanitizeInline(string $html): string
    {
        $marked = (string) preg_replace([self::LINE_BREAKS, self::CELL_ENDS], ['$0<br>', '$0 '], $html);
        $clean = $this->inline->sanitize($marked);
        $clean = (string) preg_replace('~(?:\s*<br\s*/?>)+~', '<br>', $clean);

        return trim((string) preg_replace('~^(?:\s*<br>)+|(?:<br>\s*)+$~', '', $clean));
    }
}
