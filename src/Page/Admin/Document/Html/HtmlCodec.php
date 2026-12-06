<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\BlockPlaces;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\FieldLine;
use SightPress\Core\Page\Admin\Document\FieldLines;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\ControlKind;
use SightPress\Core\Template\Message;

/**
 * The HTML editor's notation (ADR-0095, PE-2):
 *
 *     <sp-block ref="b4" type="image" spacing="large">
 *     <sp-field name="media">123</sp-field>
 *     <sp-field name="alt">A guide dog resting by a desk</sp-field>
 *     </sp-block>
 *
 * Text (`rich_text`) is its HTML inside the block, a heading block one `<h2>` to `<h6>`, a table block a real `<table>`;
 * other blocks have one `<sp-field>` per field, and blocks inside a block are in `<sp-place name="columns.2">`. The
 * `sp-` elements are read by this class's own scanner before any HTML parser sees the text, so they never reach stored
 * data; what is between them is parsed as HTML. HTML outside any block becomes new blocks: a plain heading a heading
 * block, a table a table block, the rest text blocks. What cleaning will take out is reported, never dropped silently.
 *
 * Escaping: HTML entities. `&lt;sp-block` is text; field values are written with their `<`, `>` and `&` escaped.
 */
final readonly class HtmlCodec implements DocumentCodec
{
    private const string TAG = '~<(/?)sp-(block|place|field)\b([^>]*)>~i';

    private const string ATTRIBUTE = '~([a-z][a-z0-9_-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i';

    private HtmlTable $tables;

    public function __construct(private BlockTypeCatalogue $types, private HtmlCleaning $cleaning = new HtmlCleaning())
    {
        $this->tables = new HtmlTable($this->cleaning);
    }

    public function write(BlockDocument $document): string
    {
        return implode("\n\n", array_map($this->writeBlock(...), $document->blocks));
    }

    public function read(string $text, BlockDocument $document): ReadDocument
    {
        $reading = new HtmlReading();
        $root = new HtmlFrame(null, null, [], 0);
        $stack = [$root];
        $at = 0;
        preg_match_all(self::TAG, $text, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $skip = -1;
        foreach ($tags as $tag) {
            [$whole, $offset] = $tag[0];
            if ($offset < $skip) {
                continue;
            }
            $line = substr_count($text, "\n", 0, $offset) + 1;
            $top = $stack[count($stack) - 1];
            $top->add(substr($text, $at, $offset - $at), substr_count($text, "\n", 0, $at) + 1);
            $at = $offset + strlen($whole);
            $reading->marked = true;
            $closing = $tag[1][0] === '/';
            $kind = strtolower($tag[2][0]);
            $attributes = self::attributes($tag[3][0]);
            if ($kind === 'field' && !$closing) {
                $end = stripos($text, '</sp-field>', $at);
                if ($end === false) {
                    $reading->problem($line, new Message('This <sp-field> has no </sp-field> after it.'));
                    $at = strlen($text);
                    break;
                }
                $value = substr($text, $at, $end - $at);
                $at = $end + strlen('</sp-field>');
                $skip = $at;
                if ($top->type === null) {
                    $reading->problem($line, new Message('An <sp-field> can only be inside an <sp-block>.'));
                    continue;
                }
                $top->fields[] = new FieldLine($attributes['name'] ?? '', $value, $line);
                continue;
            }
            if ($kind === 'field') {
                $reading->problem($line, new Message('This </sp-field> has no <sp-field> before it.'));
                continue;
            }
            if ($kind === 'place') {
                if ($closing) {
                    if ($top->type === null || $top->place === '') {
                        $reading->problem($line, new Message('This </sp-place> has no <sp-place> before it.'));
                        continue;
                    }
                    $top->place = '';
                    continue;
                }
                if ($top->type === null || !BlockPlaces::holdsBlocks($this->types->get($top->type)?->schema() ?? [])) {
                    $reading->problem($line, new Message('An <sp-place> can only be inside a block that holds blocks, such as columns.'));
                    continue;
                }
                $name = $attributes['name'] ?? '';
                if (BlockPlaces::parse($this->types->get($top->type)?->schema() ?? [], $name) === null) {
                    $reading->problem($line, new Message('A {type} block has no place called “{place}”.', ['type' => $this->label($top->type), 'place' => $name]));
                }
                $top->place = $name;
                $top->places[$name] ??= [];
                continue;
            }
            if (!$closing) {
                $type = $attributes['type'] ?? '';
                unset($attributes['type']);
                $ref = $attributes['ref'] ?? null;
                unset($attributes['ref']);
                if ($type === '' || preg_match('/^[a-z][a-z0-9_.]*$/', $type) !== 1) {
                    $reading->problem($line, new Message('This <sp-block> needs a type, such as type="image".'));
                }
                if ($ref !== null && preg_match('/^b[1-9]\d{0,5}$/', $ref) !== 1) {
                    $reading->problem($line, new Message('“{ref}” isn’t a block number. Block numbers are written like b4; leave ref out for a new block.', ['ref' => $ref]));
                    $ref = null;
                }
                if ($top->type !== null && $top->place === '') {
                    $reading->problem($line, new Message('A block inside another block must be inside an <sp-place>, such as <sp-place name="columns.1">.'));
                }
                $stack[] = new HtmlFrame($type, $ref, $attributes, $line);
                continue;
            }
            if ($top->type === null) {
                $reading->problem($line, new Message('This </sp-block> has no <sp-block> before it.'));
                continue;
            }
            array_pop($stack);
            $parent = $stack[count($stack) - 1];
            $block = $this->block($top, $document, $reading);
            if ($parent->type === null) {
                $parent->items[] = $block;
            } elseif ($parent->place !== '') {
                $parent->places[$parent->place][] = $block;
            }
        }
        $stack[count($stack) - 1]->add(substr($text, $at), substr_count($text, "\n", 0, min($at, strlen($text))) + 1);
        for ($open = count($stack) - 1; $open > 0; --$open) {
            $reading->problem($stack[$open]->line, new Message('This <sp-block> has no </sp-block> to end it.'));
        }

        return new ReadDocument($this->top($root, $reading), $reading->marked, $reading->problems, $reading->removed);
    }

    /**
     * @return list<DocumentBlock>
     */
    private function top(HtmlFrame $root, HtmlReading $reading): array
    {
        $blocks = [];
        foreach ($root->items as $item) {
            $blocks = [...$blocks, ...($item instanceof DocumentBlock ? [$item] : $this->content($item[0], $item[1], $reading))];
        }

        return $blocks;
    }

    /**
     * HTML outside any block as new blocks: a plain heading becomes a heading block, a table a table block, and what
     * is between them a text block.
     *
     * @return list<DocumentBlock>
     */
    private function content(string $html, int $line, HtmlReading $reading): array
    {
        if (trim($html) === '') {
            return [];
        }
        $blocks = [];
        $text = '';
        $first = $line;
        $start = $line;
        $cursor = 0;
        $flush = function () use (&$text, &$blocks, &$first, $reading): void {
            if (trim($text) !== '') {
                $reading->removed = [...$reading->removed, ...$this->cleaning->removed(trim($text), false, BlockDocument::named(null, $this->label('rich_text')))];
                $blocks[] = new DocumentBlock('rich_text', data: ['html' => trim($text)], line: $first);
            }
            $text = '';
        };
        foreach (self::parse($html)->childNodes as $node) {
            if ($node instanceof Element) {
                $position = stripos($html, '<' . $node->localName, $cursor);
                $cursor = $position === false ? $cursor : $position + 1;
                $line = $start + substr_count($html, "\n", 0, $position === false ? $cursor : $position);
                $first = trim($text) === '' ? $line : $first;
            }
            if ($node instanceof Element && preg_match('/^h([1-6])$/', $node->localName, $level) === 1 && !$node->hasAttributes() && $node->childElementCount === 0) {
                if ($level[1] === '1') {
                    $reading->problem($line, new Message('The page title is the only level-1 heading. Use <h2> to <h6> instead of <h1>.'), BlockDocument::named(null, $this->label('heading')));
                    continue;
                }
                $flush();
                $blocks[] = new DocumentBlock('heading', data: ['text' => trim((string) $node->textContent), 'level' => (int) $level[1]], line: $line);
                continue;
            }
            if ($node instanceof Element && $node->localName === 'table') {
                $flush();
                $name = BlockDocument::named(null, $this->label('table'));
                [$data, $problems, $removed] = $this->tables->read($node, $line, $name);
                $reading->add($problems, $removed);
                $blocks[] = new DocumentBlock('table', data: $data, line: $line);
                continue;
            }
            $text .= $node instanceof Element ? $node->outerHTML : htmlspecialchars((string) $node->textContent, ENT_NOQUOTES | ENT_HTML5);
        }
        $flush();

        return $blocks;
    }

    private function block(HtmlFrame $frame, BlockDocument $document, HtmlReading $reading): DocumentBlock
    {
        $type = (string) $frame->type;
        $schema = $this->types->get($type)?->schema() ?? [];
        $name = $frame->ref === null ? BlockDocument::named(null, $this->label($type)) : ($document->original($frame->ref) === null ? BlockDocument::named($frame->ref, $this->label($type)) : $document->name($frame->ref));
        $body = trim($frame->body);
        if ($frame->fields !== [] || $this->types->get($type) === null || !in_array($type, ['rich_text', 'heading'], true) && !TableShape::is($schema)) {
            if (!TableShape::is($schema) && $body !== '') {
                $reading->problem($frame->bodyLine, new Message('This block’s values go in <sp-field name="…">…</sp-field> elements; there can’t be other text or HTML in it.'), $name);
            }
            $data = $this->fields($frame->fields, TableShape::is($schema) ? self::withoutGrid($schema) : $schema, $name, $reading);
            if (TableShape::is($schema) && $body !== '') {
                $data = $this->table($body, $frame->bodyLine, $name, $reading) + $data;
            }

            return new DocumentBlock($type, $frame->ref, $data, $frame->styles, $frame->places, $frame->line);
        }
        $data = match (true) {
            $type === 'rich_text' => $this->text($body, $frame->bodyLine, $name, $reading),
            $type === 'heading' => $this->heading($body, $frame->bodyLine, $name, $reading),
            default => $this->table($body, $frame->bodyLine, $name, $reading),
        };

        return new DocumentBlock($type, $frame->ref, $data, $frame->styles, $frame->places, $frame->line);
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $html, int $line, Message $name, HtmlReading $reading): array
    {
        if ($html === '') {
            return [];
        }
        if (self::parse($html)->querySelector('table') !== null) {
            $reading->problem($line, new Message('A table can’t be inside a text block. Move it after the text block’s </sp-block>, where it becomes a table block.'), $name);
        }
        $reading->removed = [...$reading->removed, ...$this->cleaning->removed($html, false, $name)];

        return ['html' => $html];
    }

    /**
     * @return array<string, mixed>
     */
    private function heading(string $html, int $line, Message $name, HtmlReading $reading): array
    {
        $elements = array_values(array_filter(iterator_to_array(self::parse($html)->childNodes), static fn ($node): bool => !$node instanceof Text || trim((string) $node->textContent) !== ''));
        $heading = $elements[0] ?? null;
        if (count($elements) !== 1 || !$heading instanceof Element || preg_match('/^h([1-6])$/', $heading->localName, $level) !== 1) {
            $reading->problem($line, new Message('A heading block holds one heading, such as <h2>Opening hours</h2>.'), $name);

            return [];
        }
        if ($heading->childElementCount > 0) {
            $reading->removed[] = new Message('{block}: a heading is plain text, so its formatting was taken out.', ['block' => $name]);
        }

        return ['text' => trim((string) preg_replace('/\s+/u', ' ', (string) $heading->textContent)), 'level' => (int) $level[1]];
    }

    /**
     * @return array<string, mixed>
     */
    private function table(string $html, int $line, Message $name, HtmlReading $reading): array
    {
        $tables = array_values(array_filter(iterator_to_array(self::parse($html)->children), static fn (Element $element): bool => $element->localName === 'table'));
        if (count($tables) !== 1 || self::parse($html)->childElementCount !== 1) {
            $reading->problem($line, new Message('A table block holds one <table> and nothing else.'), $name);

            return [];
        }
        [$data, $problems, $removed] = $this->tables->read($tables[0], $line, $name);
        $reading->add($problems, $removed);

        return $data;
    }

    /**
     * @param list<FieldLine>      $fields
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function fields(array $fields, array $schema, Message $name, HtmlReading $reading): array
    {
        $lines = [];
        foreach ($fields as $field) {
            $property = self::property($schema, $field->name);
            $value = $property !== null && ControlKind::of($property) === ControlKind::Html ? trim($field->value) : html_entity_decode($field->value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($property !== null && ControlKind::of($property) === ControlKind::Html) {
                $reading->removed = [...$reading->removed, ...$this->cleaning->removed($value, false, $name)];
            }
            $lines[] = new FieldLine($field->name, $value, $field->line);
        }
        [$data, $problems] = FieldLines::read($schema, $lines, $name);
        $reading->add($problems, []);

        return $data;
    }

    private function writeBlock(DocumentBlock $block): string
    {
        $open = '<sp-block' . ($block->ref === null ? '' : ' ref="' . $block->ref . '"') . ' type="' . $block->type . '"';
        foreach ($block->styles as $key => $value) {
            $open .= ' ' . $key . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_HTML5) . '"';
        }

        return implode("\n", [$open . '>', ...($block->locked ? [] : $this->body($block)), '</sp-block>']);
    }

    /**
     * @return list<string>
     */
    private function body(DocumentBlock $block): array
    {
        $schema = $this->types->get($block->type)?->schema() ?? [];
        $html = $block->data['html'] ?? null;
        if ($block->type === 'rich_text' && is_string($html) && array_keys($block->data) === ['html'] && !self::hasMarkers($html)) {
            return [$html];
        }
        $text = $block->data['text'] ?? null;
        $level = $block->data['level'] ?? null;
        if ($block->type === 'heading' && is_string($text) && trim($text) !== '' && is_int($level) && $level >= 2 && $level <= 6 && count($block->data) === 2 && $text === trim((string) preg_replace('/\s+/u', ' ', $text))) {
            return [sprintf('<h%1$d>%2$s</h%1$d>', $level, htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5))];
        }
        if (TableShape::is($schema) && is_array($block->data['columns'] ?? null) && $block->data['columns'] !== []) {
            return [...$this->fieldElements(self::withoutGrid($schema), array_diff_key($block->data, ['columns' => true, 'rows' => true, 'caption' => true, 'row_headings' => true])), $this->tables->write($block->data)];
        }
        $lines = $this->fieldElements($schema, $block->data);
        foreach ($block->places as $key => $children) {
            $lines[] = '<sp-place name="' . $key . '">';
            foreach ($children as $child) {
                $lines[] = $this->writeBlock($child);
            }
            $lines[] = '</sp-place>';
        }

        return $lines;
    }

    /**
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private function fieldElements(array $schema, array $data): array
    {
        $elements = [];
        foreach (FieldLines::write($schema, $data) as $line) {
            $property = self::property($schema, $line->name);
            $html = $property !== null && ControlKind::of($property) === ControlKind::Html && !self::hasMarkers($line->value);
            $elements[] = '<sp-field name="' . $line->name . '">' . ($html ? $line->value : htmlspecialchars($line->value, ENT_NOQUOTES | ENT_HTML5)) . '</sp-field>';
        }

        return $elements;
    }

    /**
     * The schema of a field by its name in the document (`alt`, `items.2.answer`).
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>|null
     */
    private static function property(array $schema, string $name): ?array
    {
        $parts = explode('.', $name);
        $property = BlockData::properties($schema)[$parts[0]] ?? null;

        return isset($parts[2]) && $property !== null ? (BlockData::properties(BlockPlaces::items($property))[$parts[2]] ?? null) : $property;
    }

    private static function hasMarkers(string $html): bool
    {
        return preg_match(self::TAG, $html) === 1;
    }

    private function label(string $type): string
    {
        return $this->types->get($type)?->label() ?? $type;
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(string $text): array
    {
        preg_match_all(self::ATTRIBUTE, $text, $matches, PREG_SET_ORDER);
        $attributes = [];
        foreach ($matches as $match) {
            $attributes[strtolower($match[1])] = html_entity_decode(($match[2] ?? '') . ($match[3] ?? '') . ($match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $attributes;
    }

    private static function parse(string $html): Element
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR)->body ?? throw new \LogicException('An HTML document always has a body.');
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function withoutGrid(array $schema): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        unset($properties['columns'], $properties['rows']);

        return ['type' => 'object', 'properties' => $properties];
    }
}
