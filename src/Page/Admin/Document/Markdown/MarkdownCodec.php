<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Markdown;

use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Block\AbstractBlock;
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
use SightPress\Core\Template\Message;

/**
 * The Markdown editor's notation (ADR-0095, PE-1). Every block is fenced:
 *
 *     ::: block image b4 spacing=large
 *     media: 123
 *     alt: A guide dog resting by a desk
 *     :::
 *
 * Text (`rich_text`) is Markdown inside its fence, a heading is one `##` line, a table is its `caption:` and
 * `row_headings:` fields and a pipe table; other blocks are `name: value` fields. A block that holds blocks (the
 * columns) has a longer fence, and `@ columns.2` before the blocks of each place. Content outside any fence becomes
 * new blocks: a plain heading a heading block, a pipe table a table block, the rest text blocks. A document with no
 * fence at all replaces the page.
 *
 * Escaping: a line of text that would read as a marker starts with `\` (`\:::`), and inside HTML its first colon is
 * `&#58;`; in field values `\n` is a line break and `\\` a backslash.
 */
final readonly class MarkdownCodec implements DocumentCodec
{
    private const string START = '/^(:{3,})[ \t]*block[ \t]+([a-z][a-z0-9_.]*)((?:[ \t]+[^\s]+)*)[ \t]*$/';

    private const string END = '/^(:{3,})[ \t]*$/';

    private const string REF = '/^b[1-9]\d{0,5}$/';

    private const string STYLE = '/^([a-z][a-z0-9_]*)=([a-z0-9_-]+)$/';

    private const string FIELD = '/^([a-z][a-z0-9_]*(?:\.[0-9]+(?:\.[a-z][a-z0-9_]*)?)?)[ \t]*:(?:[ \t](.*))?$/';

    private MarkdownTable $tables;

    public function __construct(private BlockTypeCatalogue $types, private MarkdownText $text = new MarkdownText())
    {
        $this->tables = new MarkdownTable($this->text);
    }

    public function write(BlockDocument $document): string
    {
        return implode("\n\n", array_map($this->writeBlock(...), $document->blocks));
    }

    public function read(string $text, BlockDocument $document): ReadDocument
    {
        $reading = new MarkdownReading();
        $lines = [];
        foreach (explode("\n", $text) as $index => $line) {
            $lines[] = [$line, $index + 1];
        }
        $root = new MarkdownFrame(null, 0, 0, null, []);
        $stack = [$root];
        foreach ($lines as [$line, $number]) {
            $top = $stack[count($stack) - 1];
            if (preg_match(self::START, $line, $start) === 1) {
                $reading->marked = true;
                if ($top->type !== null && !$this->holdsBlocks($top->type)) {
                    $reading->problem($number, new Message('A block can’t start inside this one: only blocks that hold blocks, such as columns, can. End this block with its end marker first.'));
                    continue;
                }
                if ($top->type !== null && strlen($start[1]) >= $top->fence) {
                    $reading->problem($number, new Message('A block inside another needs a shorter marker: this one has {inner} colons, the block it is in {outer}.', ['inner' => strlen($start[1]), 'outer' => $top->fence]));
                    continue;
                }
                [$ref, $styles] = $this->marker(trim($start[3]), $number, $reading);
                $stack[] = new MarkdownFrame($start[2], strlen($start[1]), $number, $ref, $styles);
                continue;
            }
            if (preg_match(self::END, $line, $end) === 1) {
                $reading->marked = true;
                if ($top->type === null) {
                    $reading->problem($number, new Message('This end marker has no block to end. To write three colons as text, start the line with \\:::.'));
                    continue;
                }
                if (strlen($end[1]) !== $top->fence) {
                    $reading->problem($number, new Message('This end marker has {colons} colons, but the block it would end (line {line}) started with {fence}.', ['colons' => strlen($end[1]), 'line' => $top->line, 'fence' => $top->fence]));
                    continue;
                }
                array_pop($stack);
                $parent = $stack[count($stack) - 1];
                $block = $this->block($top, $document, $reading);
                if ($parent->type === null) {
                    $parent->items[] = $block;
                } elseif ($parent->place === '') {
                    $reading->problem($top->line, new Message('Say where this block goes in the block around it, with a line such as “@ columns.1” before it.'), BlockDocument::named($top->ref, $this->label($top->type)));
                } else {
                    $parent->places[$parent->place][] = $block;
                }
                continue;
            }
            if (str_starts_with(ltrim($line), ':::')) {
                $reading->marked = true;
                $reading->problem($number, new Message('This line looks like a block marker but can’t be read. Write “::: block type” to start a block (with its number to keep it, such as “::: block image b4”) and “:::” to end it. To write three colons as text, start the line with \\:::.'));
                continue;
            }
            if ($top->type !== null && $this->holdsBlocks($top->type) && preg_match('/^@[ \t]+(\S+)[ \t]*$/', $line, $place) === 1) {
                if (BlockPlaces::parse($this->types->get($top->type)?->schema() ?? [], $place[1]) === null) {
                    $reading->problem($number, new Message('A {type} block has no place called “{place}”.', ['type' => $this->label($top->type), 'place' => $place[1]]));
                }
                $top->place = $place[1];
                $top->places[$place[1]] ??= [];
                continue;
            }
            if ($top->type === null) {
                $root->items[] = [$line, $number];
                continue;
            }
            $top->body[] = [$line, $number];
        }
        for ($at = count($stack) - 1; $at > 0; --$at) {
            $reading->problem($stack[$at]->line, new Message('This block has no end marker. Add a line with {fence} where it ends.', ['fence' => str_repeat(':', $stack[$at]->fence)]));
        }

        return new ReadDocument($this->top($root->items, $reading), $reading->marked, $reading->problems, $reading->removed);
    }

    /**
     * The top-level blocks in order, with the content between them made into new blocks.
     *
     * @param list<DocumentBlock|array{string, int}> $items
     *
     * @return list<DocumentBlock>
     */
    private function top(array $items, MarkdownReading $reading): array
    {
        $blocks = [];
        $content = [];
        foreach ([...$items, null] as $item) {
            if (is_array($item)) {
                $content[] = $item;
                continue;
            }
            $blocks = [...$blocks, ...$this->content($content, $reading)];
            $content = [];
            if ($item !== null) {
                $blocks[] = $item;
            }
        }

        return $blocks;
    }

    /**
     * Content outside any marker as new blocks: a plain heading becomes a heading block, a pipe table a table block,
     * and the rest between them a text block.
     *
     * @param list<array{string, int}> $lines
     *
     * @return list<DocumentBlock>
     */
    private function content(array $lines, MarkdownReading $reading): array
    {
        $blocks = [];
        $text = [];
        for ($at = 0; $at < count($lines); ++$at) {
            if (MarkdownTable::starts($lines[$at][0], $lines[$at + 1][0] ?? null)) {
                $blocks = [...$blocks, ...$this->text($text, $reading)];
                $text = [];
                [$table, $problem] = MarkdownTable::take($lines, $at, BlockDocument::named(null, $this->label('table')));
                if ($problem !== null) {
                    $reading->problems[] = $problem;
                }
                [$data, $problems, $removed] = $this->tables->read($table, BlockDocument::named(null, $this->label('table')));
                $reading->add($problems, $removed);
                $blocks[] = new DocumentBlock('table', data: $data, line: $table[0][1]);
                $at += count($table) - 1;
                continue;
            }
            $text[] = $lines[$at];
        }
        return [...$blocks, ...$this->text($text, $reading)];
    }

    /**
     * Text outside any marker: plain headings become heading blocks, the rest text blocks.
     *
     * @param list<array{string, int}> $lines
     *
     * @return list<DocumentBlock>
     */
    private function text(array $lines, MarkdownReading $reading): array
    {
        if (trim(implode('', array_column($lines, 0))) === '') {
            return [];
        }
        $offset = $lines[0][1] - 1;
        $markdown = implode("\n", array_column($lines, 0));
        $blocks = [];
        $html = '';
        $first = null;
        $state = new MarkdownState($offset, BlockDocument::named(null, $this->label('rich_text')));
        foreach ($this->text->parse($markdown)->children() as $node) {
            $line = ($node instanceof AbstractBlock ? (int) $node->getStartLine() : 1) + $offset;
            if ($node instanceof Heading && $node->getLevel() > 1 && MarkdownText::isPlain($node)) {
                if ($html !== '') {
                    $blocks[] = new DocumentBlock('rich_text', data: ['html' => $html], line: (int) $first);
                    $html = '';
                }
                $blocks[] = new DocumentBlock('heading', data: ['text' => trim(MarkdownText::text($node)), 'level' => $node->getLevel()], line: $line);
                continue;
            }
            $first = $html === '' ? $line : $first;
            $html .= $this->text->blockHtml($node, $state);
        }
        $reading->add($state->problems, $state->removed);
        if ($html !== '') {
            $blocks[] = new DocumentBlock('rich_text', data: ['html' => $html], line: (int) $first);
        }

        return $blocks;
    }

    /**
     * The ref and looks written in a start marker.
     *
     * @return array{?string, array<string, string>}
     */
    private function marker(string $rest, int $line, MarkdownReading $reading): array
    {
        $ref = null;
        $styles = [];
        foreach ($rest === '' ? [] : explode(' ', (string) preg_replace('/[ \t]+/', ' ', $rest)) as $index => $word) {
            if ($index === 0 && preg_match(self::REF, $word) === 1) {
                $ref = $word;
            } elseif (preg_match(self::STYLE, $word, $style) === 1) {
                $styles[$style[1]] = $style[2];
            } else {
                $reading->problem($line, new Message('“{word}” can’t be read in a block marker. After the type come the block’s number (such as b4) and its looks (such as spacing=large).', ['word' => $word]));
            }
        }

        return [$ref, $styles];
    }

    private function block(MarkdownFrame $frame, BlockDocument $document, MarkdownReading $reading): DocumentBlock
    {
        $type = (string) $frame->type;
        $schema = $this->types->get($type)?->schema() ?? [];
        $name = $frame->ref === null ? BlockDocument::named(null, $this->label($type)) : ($document->original($frame->ref) === null ? BlockDocument::named($frame->ref, $this->label($type)) : $document->name($frame->ref));
        $body = $frame->body;
        $data = [];
        if ($type === 'rich_text' && $this->types->get($type) !== null) {
            $markdown = implode("\n", array_column($body, 0));
            [$html, $problems, $removed] = trim($markdown) === '' ? ['', [], []] : $this->text->read($markdown, $body[0][1] ?? $frame->line, $name);
            $reading->add($problems, $removed);
            $data = $html === '' ? [] : ['html' => $html];
        } elseif ($type === 'heading' && $this->types->get($type) !== null && self::isHeading($body)) {
            $line = array_values(array_filter($body, static fn (array $line): bool => trim($line[0]) !== ''))[0];
            preg_match('/^(#{1,6})[ \t]+(.*)$/', trim($line[0]), $heading);
            [$text, $removed] = $this->text->readPlain($heading[2] ?? '', $line[1], $name);
            $reading->add([], $removed);
            $data = ['text' => $text, 'level' => strlen($heading[1] ?? '')];
        } elseif (TableShape::is($schema)) {
            $data = $this->table($body, $schema, $name, $reading);
        } else {
            $data = $this->fields($body, $schema, $name, $reading);
        }

        return new DocumentBlock($type, $frame->ref, $data, $frame->styles, $frame->places, $frame->line);
    }

    /**
     * A table block: its fields, then its pipe table.
     *
     * @param list<array{string, int}> $body
     * @param array<string, mixed>     $schema
     *
     * @return array<string, mixed>
     */
    private function table(array $body, array $schema, Message $name, MarkdownReading $reading): array
    {
        $fields = [];
        for ($at = 0; $at < count($body); ++$at) {
            if (MarkdownTable::starts($body[$at][0], $body[$at + 1][0] ?? null)) {
                [$lines, $problem] = MarkdownTable::take($body, $at, $name);
                $rest = array_slice($body, $at + count($lines));
                if ($problem !== null) {
                    $reading->problems[] = $problem;
                } elseif (trim(implode('', array_column($rest, 0))) !== '') {
                    $first = array_values(array_filter($rest, static fn (array $line): bool => trim($line[0]) !== ''))[0];
                    $reading->problem($first[1], new Message('A table block holds one table and nothing after it. Move this after the block’s end marker (:::).'), $name);
                }
                [$grid, $problems, $removed] = $this->tables->read($lines, $name);
                $reading->add($problems, $removed);

                return $this->fields($fields, self::withoutGrid($schema), $name, $reading) + $grid;
            }
            $fields[] = $body[$at];
        }

        return $this->fields($fields, self::withoutGrid($schema), $name, $reading);
    }

    /**
     * @param list<array{string, int}> $body
     * @param array<string, mixed>     $schema
     *
     * @return array<string, mixed>
     */
    private function fields(array $body, array $schema, Message $name, MarkdownReading $reading): array
    {
        $lines = [];
        foreach ($body as [$line, $number]) {
            if (trim($line) === '') {
                continue;
            }
            if (preg_match(self::FIELD, $line, $field) !== 1) {
                $reading->problem($number, new Message('This line isn’t a field of the block. Write fields as “name: value”, one on each line.'), $name);
                continue;
            }
            $lines[] = new FieldLine($field[1], self::unescape($field[2] ?? ''), $number);
        }
        [$data, $problems] = FieldLines::read($schema, $lines, $name);
        $reading->add($problems, []);

        return $data;
    }

    private function writeBlock(DocumentBlock $block): string
    {
        $fence = str_repeat(':', 3 + self::height($block));
        $marker = $fence . ' block ' . $block->type . ($block->ref === null ? '' : ' ' . $block->ref);
        foreach ($block->styles as $key => $value) {
            $marker .= ' ' . $key . '=' . $value;
        }
        $body = $block->locked ? [] : $this->body($block);

        return implode("\n", [$marker, ...$body, $fence]);
    }

    /**
     * @return list<string>
     */
    private function body(DocumentBlock $block): array
    {
        $schema = $this->types->get($block->type)?->schema() ?? [];
        $html = $block->data['html'] ?? null;
        if ($block->type === 'rich_text' && is_string($html) && array_keys($block->data) === ['html']) {
            return [$this->text->write($html)];
        }
        $text = $block->data['text'] ?? null;
        $level = $block->data['level'] ?? null;
        if ($block->type === 'heading' && is_string($text) && trim($text) !== '' && is_int($level) && $level >= 1 && $level <= 6 && count($block->data) === 2) {
            return [str_repeat('#', $level) . ' ' . MarkdownText::plain(trim($text))];
        }
        if (TableShape::is($schema)) {
            $lines = $this->fieldLines(self::withoutGrid($schema), array_diff_key($block->data, ['columns' => true, 'rows' => true]));
            $table = $this->tables->write($block->data);

            return $table === [] ? $lines : [...$lines, ...($lines === [] ? [] : ['']), ...$table];
        }
        $lines = $this->fieldLines($schema, $block->data);
        foreach ($block->places as $key => $children) {
            $lines[] = '@ ' . $key;
            foreach ($children as $child) {
                $lines[] = $this->writeBlock($child);
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private function fieldLines(array $schema, array $data): array
    {
        return array_map(static fn (FieldLine $line): string => $line->name . ':' . ($line->value === '' ? '' : ' ' . self::escape($line->value)), FieldLines::write($schema, $data));
    }

    private function holdsBlocks(string $type): bool
    {
        return BlockPlaces::holdsBlocks($this->types->get($type)?->schema() ?? []);
    }

    private function label(string $type): string
    {
        return $this->types->get($type)?->label() ?? $type;
    }

    /**
     * How many levels of blocks are inside the block.
     */
    private static function height(DocumentBlock $block): int
    {
        $height = 0;
        foreach ($block->places as $children) {
            foreach ($children as $child) {
                $height = max($height, self::height($child) + 1);
            }
        }

        return $height;
    }

    /**
     * Whether a heading block's body is one `##` line (otherwise it is read as fields).
     *
     * @param list<array{string, int}> $body
     */
    private static function isHeading(array $body): bool
    {
        $lines = array_values(array_filter($body, static fn (array $line): bool => trim($line[0]) !== ''));

        return count($lines) === 1 && preg_match('/^#{1,6}[ \t]+\S/', trim($lines[0][0])) === 1;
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

    private static function escape(string $value): string
    {
        return str_replace(['\\', "\n"], ['\\\\', '\\n'], $value);
    }

    private static function unescape(string $value): string
    {
        return (string) preg_replace_callback('/\\\\([\\\\n])/', static fn (array $match): string => $match[1] === 'n' ? "\n" : '\\', $value);
    }
}
