<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Text;

use Dom\Element;
use Dom\HTMLDocument;
use SightPress\Core\Block\Contract\BlockStyleChoices;
use SightPress\Core\Block\Contract\BlockStyleLabels;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\Assembly;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\BlockPlaces;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\FieldLine;
use SightPress\Core\Page\Admin\Document\FieldLines;
use SightPress\Core\Page\Admin\Document\LabelledCodec;
use SightPress\Core\Page\Admin\Document\LossyCodec;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\ControlKind;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Module\Block\BlockStyles;

/**
 * The text-only editor's notation (ADR-0095, PE-3), a convenience editor without text formats:
 *
 *     [Block 4: Picture]
 *     Media number: 123
 *     Alternative text: A guide dog resting by a desk
 *     [End of block 4]
 *
 * Markers, labels and yes/no are in the person's admin language. Looks are `Look, Space above and below: Large` lines
 * right after the marker. A text block is plain paragraphs, `- ` and `1. ` lists and links as `words <address>`; a
 * heading block a `Level:` line and its words; a table its `Caption:`, `First column is headings:`, `Alignment:`,
 * `Columns:` and `Row:` lines, cells split by ` | `. Blocks inside a block follow a `[Column 2]` line; their marker says
 * where they were (`[Block 5, Column 2, block 1: Text]`), but where they are written decides. A new block is `[New
 * block: Table]` … `[End of new block]`. Text outside any marker becomes text blocks; lines with bars are text there.
 *
 * Escaping: a line that would read as a marker starts with `\`; in values and cells `\n` is a line break, `\|` a bar
 * and `\\` a backslash.
 */
final readonly class TextCodec implements LabelledCodec, LossyCodec
{
    /** Items of a list up to this number are written with their labels ("Button 2, Text"); later ones by name. */
    private const int LABELLED_ITEMS = 100;

    private TextWords $words;

    public function __construct(private BlockTypeCatalogue $types, private ?Translations $translations = null, string $locale = 'en-GB')
    {
        $this->words = new TextWords($translations, $locale);
    }

    public function inLanguage(string $locale): self
    {
        return new self($this->types, $this->translations, $locale);
    }

    public function write(BlockDocument $document): string
    {
        return implode("\n\n", array_map(fn (DocumentBlock $block): string => $this->writeBlock($block, null), $document->blocks));
    }

    public function read(string $text, BlockDocument $document): ReadDocument
    {
        $reading = new TextReading();
        $root = new TextFrame(null, null, 0, null);
        $stack = [$root];
        foreach (explode("\n", $text) as $index => $line) {
            $number = $index + 1;
            $top = $stack[count($stack) - 1];
            $marker = preg_match('/^\[(.*)\]\s*$/u', $line, $inside) === 1 ? trim($inside[1]) : null;
            if ($marker === null || str_starts_with($line, '\\[')) {
                if ($top->type === null) {
                    $root->items[] = [$line, $number];
                } else {
                    $top->lines[] = [$line, $number];
                }
                continue;
            }
            if (preg_match($this->words->pattern('End of new block', []), $marker) === 1 || preg_match($this->words->pattern('End of block {number}', ['number' => '\d+']), $marker, $end) === 1) {
                $reading->marked = true;
                $ref = isset($end['number']) ? 'b' . $end['number'] : null;
                if ($top->type === null) {
                    $reading->problem($number, new Message('This end marker has no block to end. To write a line in square brackets as text, start it with \\[.'));
                    continue;
                }
                if ($top->ref !== $ref) {
                    $reading->problem($number, new Message('This end marker doesn’t match the block that is open here, which starts on line {line}.', ['line' => $top->line]));
                    continue;
                }
                array_pop($stack);
                $parent = $stack[count($stack) - 1];
                $block = $this->block($top, $document, $reading);
                if ($parent->type === null) {
                    $parent->items[] = $block;
                } elseif ($parent->place === '' && BlockPlaces::holdsBlocks($this->types->get($parent->type)?->schema() ?? [])) {
                    $reading->problem($top->line, new Message('Say where this block goes in the block around it, with a line such as “[{place}]” before it.', ['place' => $this->placeLabel($parent->type, 'columns.1')]), $block->ref === null ? BlockDocument::named(null, $this->label($block->type)) : BlockDocument::named($block->ref, $this->label($block->type)));
                } elseif ($parent->place !== '') {
                    $parent->places[$parent->place][] = $block;
                }
                continue;
            }
            $start = $this->start($marker);
            if ($start !== null) {
                $reading->marked = true;
                [$ref, $type] = $start;
                if ($type === null) {
                    $reading->problem($number, new Message('“{type}” isn’t a kind of block on this site. Write the block’s kind as the block view names it, such as Text or Picture.', ['type' => $this->typeWords($marker)]));
                    $type = '';
                }
                if ($top->type !== null && !BlockPlaces::holdsBlocks($this->types->get($top->type)?->schema() ?? [])) {
                    $reading->problem($number, new Message('A block can’t start inside this one: only blocks that hold blocks, such as columns, can. End this block with its end marker first.'));
                }
                $stack[] = new TextFrame($type, $ref, $number, $top->type === null ? null : $top);
                continue;
            }
            $place = $top->type === null ? null : $this->place($top->type, $marker);
            if ($place !== null) {
                $top->place = $place;
                $top->places[$place] ??= [];
                continue;
            }
            $reading->marked = true;
            $reading->problem($number, new Message('This line looks like a block marker but can’t be read. A block starts with a line such as “[Block 4: Picture]” or “[New block: Text]” and ends with “[End of block 4]” or “[End of new block]”. To write a line in square brackets as text, start it with \\[.'));
        }
        for ($open = count($stack) - 1; $open > 0; --$open) {
            $frame = $stack[$open];
            $reading->problem($frame->line, new Message('This block has no end marker. Add a line such as “[{end}]” where it ends.', ['end' => $frame->ref === null ? $this->words->say(Message::of('End of new block')) : $this->words->say(Message::of('End of block {number}'), ['number' => substr($frame->ref, 1)])]));
        }

        return new ReadDocument($this->top($root), $reading->marked, $reading->problems, $reading->removed);
    }

    public function losses(BlockDocument $opened, Assembly $assembly): array
    {
        $lost = [];
        $lang = [];
        foreach ($assembly->replaced ? $opened->refs() : $assembly->changed as $ref) {
            $original = $opened->original($ref) ?? [];
            $formats = self::formats(self::htmlOf($original, $this->types->get(is_string($original['type'] ?? null) ? $original['type'] : '')?->schema() ?? []));
            if (isset($formats['lang'])) {
                $lang[] = $opened->name($ref);
                unset($formats['lang']);
            }
            if ($formats !== []) {
                $lost[] = new Message('{block} loses: {formats}', ['block' => $opened->name($ref), 'formats' => Message::list(array_values($formats))]);
            }
        }

        return [$lost, $lang];
    }

    /**
     * @return list<DocumentBlock>
     */
    private function top(TextFrame $root): array
    {
        $blocks = [];
        $lines = [];
        foreach ($root->items as $item) {
            if ($item instanceof DocumentBlock) {
                $blocks = [...$blocks, ...$this->text($lines), $item];
                $lines = [];
                continue;
            }
            $lines[] = $item;
        }

        return [...$blocks, ...$this->text($lines)];
    }

    /**
     * Text outside any marker as text blocks, split where a block would be too long.
     *
     * @param list<array{string, int}> $lines
     *
     * @return list<DocumentBlock>
     */
    private function text(array $lines): array
    {
        $text = trim(implode("\n", array_column($lines, 0)));
        if ($text === '') {
            return [];
        }
        $blocks = [];
        $chunk = '';
        foreach (explode("\n\n", (string) preg_replace('/\n[ \t]*\n/', "\n\n", $text)) as $paragraph) {
            if ($chunk !== '' && mb_strlen($chunk) + mb_strlen($paragraph) > 50_000) {
                $blocks[] = new DocumentBlock('rich_text', data: ['html' => TextPlain::read($chunk)], line: $lines[0][1]);
                $chunk = '';
            }
            $chunk .= ($chunk === '' ? '' : "\n\n") . $paragraph;
        }
        $blocks[] = new DocumentBlock('rich_text', data: ['html' => TextPlain::read($chunk)], line: $lines[0][1]);

        return $blocks;
    }

    private function block(TextFrame $frame, BlockDocument $document, TextReading $reading): DocumentBlock
    {
        $type = (string) $frame->type;
        $schema = $this->types->get($type)?->schema() ?? [];
        $name = $frame->ref === null || $document->original($frame->ref) === null ? BlockDocument::named($frame->ref, $this->label($type)) : $document->name($frame->ref);
        $lines = $frame->lines;
        $styles = [];
        while ($lines !== [] && ($look = $this->look($type, trim($lines[0][0]))) !== null) {
            if ($look === []) {
                $reading->problem($lines[0][1], new Message('This look can’t be read. Write it as “{example}”, with a look the block view offers for this block.', ['example' => $this->words->say(Message::of('Look, {option}'), ['option' => $this->words->say(BlockStyleLabels::choice('spacing'))]) . ': …']), $name);
            }
            $styles += $look;
            array_shift($lines);
        }
        $data = match (true) {
            $this->types->get($type) === null => $this->fields($lines, [], $name, $reading),
            $type === 'rich_text' && !$this->hasFields($lines, $schema) => ($html = TextPlain::read(implode("\n", array_column($lines, 0)))) === '' ? [] : ['html' => $html],
            $type === 'heading' && !$this->hasFields($lines, $schema, true) => $this->heading($lines, $name, $reading),
            TableShape::is($schema) => $this->table($lines, $name, $reading),
            default => $this->fields($lines, $schema, $name, $reading),
        };

        return new DocumentBlock($type, $frame->ref, $data, $styles, $frame->places, $frame->line);
    }

    /**
     * The ref and type of a start marker, or null when it isn't one.
     *
     * @return array{?string, ?string}|null
     */
    private function start(string $marker): ?array
    {
        if (preg_match($this->words->pattern('New block: {type}', ['type' => '.+']), $marker, $new) === 1) {
            return [null, $this->type($new['type'])];
        }
        if (preg_match($this->words->pattern('Block {number}, {place}, block {index}: {type}', ['number' => '\d+', 'place' => '.+?', 'index' => '\d+', 'type' => '.+']), $marker, $nested) === 1
            || preg_match($this->words->pattern('Block {number}: {type}', ['number' => '\d+', 'type' => '.+']), $marker, $nested) === 1) {
            return ['b' . ltrim($nested['number'], '0'), $this->type($nested['type'])];
        }

        return null;
    }

    private function typeWords(string $marker): string
    {
        return trim((string) preg_replace('/^.*:\s*/u', '', $marker));
    }

    /**
     * The type a label names: its label in this language or in British English, or its name.
     */
    private function type(string $words): ?string
    {
        $words = mb_strtolower(trim($words));
        foreach ($this->types->all() as $name => $type) {
            if ($words === $name || in_array($words, $this->words->both($type->label()), true)) {
                return $name;
            }
        }

        // A type that isn't installed (a locked block) is written by its name; the assembler says if it is unknown.
        return preg_match('/^[a-z][a-z0-9_]*\.[a-z0-9_.]+$/', $words) === 1 ? $words : null;
    }

    /**
     * The place a `[Column 2]` line names in a block of the type, or null.
     */
    private function place(string $type, string $words): ?string
    {
        $schema = $this->types->get($type)?->schema() ?? [];
        foreach (BlockData::properties($schema) as $name => $property) {
            if (ControlKind::of($property) === ControlKind::Blocks && in_array(mb_strtolower($words), [...$this->words->both(self::title($property, $name)), $name], true)) {
                return $name;
            }
            $lists = ControlKind::of($property) === ControlKind::Items ? BlockPlaces::blockLists(BlockPlaces::items($property)) : [];
            if ($lists !== [] && preg_match('/^(.+?)\s+(\d{1,3})$/u', $words, $item) === 1 && in_array(mb_strtolower($item[1]), [...$this->words->both(self::title(BlockPlaces::items($property), 'Item')), $name], true)) {
                return $name . '.' . (int) $item[2];
            }
        }

        return null;
    }

    private function placeLabel(string $type, string $key): string
    {
        $schema = $this->types->get($type)?->schema() ?? [];
        $parts = explode('.', $key);
        $property = BlockData::properties($schema)[$parts[0]] ?? [];
        if (!isset($parts[1])) {
            return $this->words->say(self::title($property, $parts[0]));
        }
        $lists = BlockPlaces::blockLists(BlockPlaces::items($property));

        return $this->words->say(self::title(BlockPlaces::items($property), 'Item')) . ' ' . $parts[1] . (isset($parts[2]) && count($lists) > 1 ? ', ' . $parts[2] : '');
    }

    /**
     * The looks a `Look, …: …` line sets: `[]` when it is one that can't be read, null when it isn't a look line.
     *
     * @return array<string, string>|null
     */
    private function look(string $type, string $line): ?array
    {
        if (preg_match($this->words->pattern('Look, {option}', ['option' => '[^:]+']) . '', preg_replace('/:.*$/su', '', $line) ?? '', $option) !== 1 || !str_contains($line, ':')) {
            return null;
        }
        $value = mb_strtolower(trim((string) preg_replace('/^[^:]*:/su', '', $line)));
        $styles = $this->types->stylesOf($type) ?? new BlockStyles();
        foreach (BlockStyleChoices::choices($styles) as $key => $values) {
            if (!in_array(mb_strtolower(trim($option['option'])), [...$this->words->both(BlockStyleLabels::choice($key)), $key], true)) {
                continue;
            }
            foreach (BlockStyleLabels::values($styles, $key) as $choice => $label) {
                if (in_array($value, [...$this->words->both($label), (string) $choice], true)) {
                    return [$key => (string) $choice];
                }
            }
        }

        return [];
    }

    /**
     * @param list<array{string, int}> $lines
     *
     * @return array<string, mixed>
     */
    private function heading(array $lines, Message $name, TextReading $reading): array
    {
        $level = null;
        $words = [];
        foreach ($lines as [$line, $number]) {
            if ($level === null && preg_match($this->words->pattern('Level: {level}', ['level' => '.*']), trim($line), $match) === 1) {
                $level = trim($match['level']);
                if (preg_match('/^\d$/', $level) !== 1) {
                    $reading->problem($number, new Message('The level of a heading is a number from 2 to 6.'), $name);
                }
                continue;
            }
            if (trim($line) !== '') {
                $words[] = trim($line);
            }
        }
        $text = trim(html_entity_decode(strip_tags(TextPlain::read(implode(' ', $words))), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return ($text === '' ? [] : ['text' => $text]) + (is_string($level) && preg_match('/^\d$/', $level) === 1 ? ['level' => (int) $level] : []);
    }

    /**
     * @param list<array{string, int}> $lines
     *
     * @return array<string, mixed>
     */
    private function table(array $lines, Message $name, TextReading $reading): array
    {
        $data = [];
        $aligns = null;
        $headings = null;
        $rows = [];
        foreach ($lines as [$line, $number]) {
            if (trim($line) === '') {
                continue;
            }
            [$label, $value] = array_pad(explode(':', $line, 2), 2, null);
            $label = mb_strtolower(trim((string) $label));
            $value = trim((string) $value);
            match (true) {
                $value !== '' && in_array($label, $this->words->both('Caption'), true) || ($value === '' && in_array($label, $this->words->both('Caption'), true)) => $value === '' ? null : $data['caption'] = self::unescape($value),
                in_array($label, $this->words->both('First column is headings'), true) => $data['row_headings'] = in_array(mb_strtolower($value), $this->words->both('Yes'), true) || mb_strtolower($value) === 'yes',
                in_array($label, $this->words->both('Alignment'), true) => $aligns = [$number, self::cells($value)],
                in_array($label, $this->words->both('Columns'), true) => $headings = [$number, self::cells($value)],
                in_array($label, $this->words->both('Row'), true) => $rows[] = [$number, self::cells($value)],
                default => $reading->problem($number, new Message('This line isn’t part of a table. A table is written with Caption:, First column is headings:, Alignment:, Columns: and Row: lines.'), $name),
            };
        }
        if (($data['row_headings'] ?? null) === false) {
            unset($data['row_headings']);
        }
        if ($headings === null) {
            if ($rows !== []) {
                $reading->problem($rows[0][0], new Message('Write the table’s column headings on a Columns: line before its rows.'), $name);
            }

            return $data;
        }
        $count = count($headings[1]);
        $columns = [];
        foreach ($headings[1] as $index => $heading) {
            $align = $aligns === null ? 'start' : mb_strtolower($aligns[1][$index] ?? 'start');
            $columns[] = ($heading === '' ? [] : ['heading' => self::unescape($heading)]) + (in_array($align, ['center', 'end'], true) ? ['align' => $align] : []);
        }
        if ($aligns !== null && count($aligns[1]) !== $count) {
            $reading->problem($aligns[0], new Message('The Alignment: line has {aligns, plural, one {# column} other {# columns}}, but the table has {count}. Write start, center or end for each column.', ['aligns' => count($aligns[1]), 'count' => $count]), $name);
        }
        $data['columns'] = $columns;
        $data['rows'] = [];
        foreach ($rows as [$number, $cells]) {
            if (count($cells) !== $count) {
                $reading->problem($number, new Message('This row has {cells, plural, one {# cell} other {# cells}}, but the table has {count, plural, one {# column} other {# columns}}. Split the cells with |, an empty one between two bars.', ['cells' => count($cells), 'count' => $count]), $name);
                continue;
            }
            $data['rows'][] = ['cells' => array_map(static fn (string $cell): array => $cell === '' ? [] : ['html' => TextPlain::readCell($cell)], $cells)];
        }

        return $data;
    }

    /**
     * @param list<array{string, int}> $lines
     * @param array<string, mixed>     $schema
     *
     * @return array<string, mixed>
     */
    private function fields(array $lines, array $schema, Message $name, TextReading $reading): array
    {
        $labels = $this->fieldNames($schema);
        $fields = [];
        foreach ($lines as [$line, $number]) {
            if (trim($line) === '') {
                continue;
            }
            $match = self::split($line, $labels);
            if ($match === null) {
                $reading->problem($number, new Message('This line isn’t a field of the block. Write fields as “Label: value”, one on each line.'), $name);
                continue;
            }
            [$label, $value] = $match;
            $field = $labels[mb_strtolower($label)] ?? $label;
            $property = self::property($schema, $field);
            $fields[] = new FieldLine($field, $this->value($property, self::unescape($value)), $number);
        }
        [$data, $problems] = FieldLines::read($schema, $fields, $name);
        $reading->add($problems);

        return $data;
    }

    /**
     * @param list<array{string, int}> $lines
     * @param array<string, mixed>     $schema
     */
    private function hasFields(array $lines, array $schema, bool $level = false): bool
    {
        $labels = $this->fieldNames($schema);
        foreach ($lines as [$line]) {
            if (trim($line) === '') {
                continue;
            }
            $label = mb_strtolower(self::split($line, $labels)[0] ?? '');

            return isset($labels[$label]) && !($level && in_array($label, $this->words->both('Level'), true));
        }

        return false;
    }

    /**
     * A written value as {@see FieldLines} reads it: yes and no, and a choice's label as its value.
     *
     * @param array<string, mixed>|null $property
     */
    private function value(?array $property, string $value): string
    {
        if ($property === null) {
            return $value;
        }
        if (ControlKind::of($property) === ControlKind::Checkbox) {
            return match (true) {
                in_array(mb_strtolower(trim($value)), $this->words->both('Yes'), true) => 'yes',
                in_array(mb_strtolower(trim($value)), $this->words->both('No'), true) => 'no',
                default => $value,
            };
        }
        if (ControlKind::of($property) === ControlKind::Html) {
            return TextPlain::read($value);
        }
        foreach (is_array($property['enumLabels'] ?? null) ? $property['enumLabels'] : [] as $choice => $label) {
            if (is_string($label) && in_array(mb_strtolower(trim($value)), $this->words->both($label), true)) {
                return (string) $choice;
            }
        }

        return $value;
    }

    private function writeBlock(DocumentBlock $block, ?string $where): string
    {
        $label = $this->label($block->type);
        $start = match (true) {
            $block->ref === null => $this->words->say(Message::of('New block: {type}'), ['type' => $label]),
            $where === null => $this->words->say(Message::of('Block {number}: {type}'), ['number' => substr($block->ref, 1), 'type' => $label]),
            default => $this->words->say(Message::of('Block {number}, {place}, block {index}: {type}'), ['number' => substr($block->ref, 1), 'place' => $where, 'index' => (string) $block->line, 'type' => $label]),
        };
        $end = $block->ref === null ? $this->words->say(Message::of('End of new block')) : $this->words->say(Message::of('End of block {number}'), ['number' => substr($block->ref, 1)]);
        $lines = ['[' . $start . ']'];
        foreach ($block->styles as $key => $value) {
            $styles = $this->types->stylesOf($block->type);
            $values = $styles === null ? [] : BlockStyleLabels::values($styles, $key);
            $lines[] = $this->words->say(Message::of('Look, {option}'), ['option' => $this->words->say(BlockStyleLabels::choice($key))]) . ': ' . $this->words->say($values[$value] ?? $value);
        }
        if (!$block->locked) {
            $lines = [...$lines, ...$this->body($block)];
        }
        $lines[] = '[' . $end . ']';

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function body(DocumentBlock $block): array
    {
        $schema = $this->types->get($block->type)?->schema() ?? [];
        $html = $block->data['html'] ?? null;
        if ($block->type === 'rich_text' && is_string($html) && array_keys($block->data) === ['html']) {
            $text = TextPlain::write($html);

            return [$this->escapeLooks($text)];
        }
        $words = $block->data['text'] ?? null;
        $level = $block->data['level'] ?? null;
        if ($block->type === 'heading' && is_string($words) && is_int($level) && count($block->data) === 2 && trim($words) !== '') {
            return [$this->words->say(Message::of('Level: {level}'), ['level' => (string) $level]), $this->escapeLooks(TextPlain::write('<p>' . htmlspecialchars($words, ENT_NOQUOTES | ENT_HTML5) . '</p>'))];
        }
        if (TableShape::is($schema) && is_array($block->data['columns'] ?? null)) {
            return $this->writeTable($block->data);
        }
        $lines = [];
        $labels = $this->fieldNames($schema, true);
        foreach (FieldLines::write($schema, $block->data) as $line) {
            $property = self::property($schema, $line->name);
            $lines[] = ($labels[$line->name] ?? $line->name) . ': ' . self::escape($this->written($property ?? [], $line->value));
        }
        foreach ($block->places as $key => $children) {
            $lines[] = '[' . $this->placeLabel($block->type, $key) . ']';
            foreach ($children as $index => $child) {
                $lines[] = $this->writeBlock(new DocumentBlock($child->type, $child->ref, $child->data, $child->styles, $child->places, $index + 1, $child->locked), $this->placeLabel($block->type, $key));
            }
        }

        return $lines;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private function writeTable(array $data): array
    {
        $lines = [];
        if (is_string($data['caption'] ?? null)) {
            $lines[] = $this->words->say(Message::of('Caption')) . ': ' . self::escape($data['caption']);
        }
        if (($data['row_headings'] ?? false) === true) {
            $lines[] = $this->words->say(Message::of('First column is headings')) . ': ' . $this->words->say(Message::of('Yes'));
        }
        $columns = is_array($data['columns'] ?? null) ? array_values($data['columns']) : [];
        $aligns = array_map(static fn (mixed $column): string => is_array($column) && is_string($column['align'] ?? null) ? $column['align'] : 'start', $columns);
        if (array_any($aligns, static fn (string $align): bool => $align !== 'start')) {
            $lines[] = $this->words->say(Message::of('Alignment')) . ': ' . implode(' | ', $aligns);
        }
        $lines[] = $this->words->say(Message::of('Columns')) . ': ' . implode(' | ', array_map(static fn (mixed $column): string => is_array($column) && is_string($column['heading'] ?? null) ? str_replace(['\\', '|', "\n"], ['\\\\', '\\|', '\\n'], $column['heading']) : '', $columns));
        /** @var array<string, mixed> $grid */
        $grid = $data;
        foreach (TableShape::grid($grid) as $cells) {
            $lines[] = $this->words->say(Message::of('Row')) . ': ' . implode(' | ', array_map(static fn (?string $html): string => $html === null ? '' : TextPlain::writeCell($html), $cells));
        }

        return $lines;
    }

    /**
     * A value as it is written: yes and no in the admin language, a choice by its label, rich text as plain text.
     *
     * @param array<string, mixed> $property
     */
    private function written(array $property, string $value): string
    {
        $kind = ControlKind::of($property);
        $labels = is_array($property['enumLabels'] ?? null) ? $property['enumLabels'] : [];

        return match (true) {
            $kind === ControlKind::Checkbox => ($value === 'yes' ? $this->words->say(Message::of('Yes')) : $this->words->say(Message::of('No'))),
            $kind === ControlKind::Html => TextPlain::write($value),
            is_string($labels[$value] ?? null) => $this->words->say($labels[$value]),
            default => $value,
        };
    }

    /**
     * Label (lower-cased) => field name, in this language and in British English, with the names themselves; a label
     * two fields share is left out, so they are written by name. With `$write`, field name => label instead.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, string>
     */
    private function fieldNames(array $schema, bool $write = false): array
    {
        $labels = [];
        foreach (BlockData::properties($schema) as $name => $property) {
            if (ControlKind::of($property) !== ControlKind::Items) {
                $labels[$name] = $this->words->say(self::title($property, $name));
                continue;
            }
            $items = BlockPlaces::items($property);
            $item = $this->words->say(self::title($items, 'Item'));
            foreach (range(1, self::LABELLED_ITEMS) as $index) {
                $labels[$name . '.' . $index] = $item . ' ' . $index;
                foreach (BlockData::properties($items) as $field => $inner) {
                    $labels[$name . '.' . $index . '.' . $field] = $item . ' ' . $index . ', ' . $this->words->say(self::title($inner, $field));
                }
            }
        }
        $counts = array_count_values(array_map(mb_strtolower(...), $labels));
        $labels = array_filter($labels, static fn (string $label): bool => $counts[mb_strtolower($label)] === 1);
        if ($write) {
            return array_flip(array_flip($labels));
        }
        $names = [];
        foreach ($labels as $name => $label) {
            $names[mb_strtolower($label)] = $name;
        }

        return $names;
    }

    private function label(string $type): string
    {
        $label = $this->types->get($type)?->label();

        return $label === null ? $type : $this->words->say($label);
    }

    private function escapeLooks(string $text): string
    {
        $first = explode("\n", $text, 2)[0];

        return $this->look('rich_text', $first) !== null || preg_match($this->words->pattern('Level: {level}', ['level' => '.*']), $first) === 1 ? "\n" . $text : $text;
    }

    /**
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

    /**
     * @param array<string, mixed> $property
     */
    private static function title(array $property, string $name): string
    {
        return is_string($property['title'] ?? null) && $property['title'] !== '' ? $property['title'] : ucfirst(str_replace('_', ' ', $name));
    }

    /**
     * A `Label: value` line split at the colon after the longest known label it starts with (labels can have colons
     * in them), or at the first colon.
     *
     * @param array<string, string> $labels lower-cased label => field name
     *
     * @return array{string, string}|null
     */
    private static function split(string $line, array $labels): ?array
    {
        $lower = mb_strtolower($line);
        $best = '';
        foreach (array_keys($labels) as $label) {
            if (mb_strlen($label) > mb_strlen($best) && str_starts_with($lower, $label . ':')) {
                $best = $label;
            }
        }
        if ($best !== '') {
            return [mb_substr($line, 0, mb_strlen($best)), ltrim(mb_substr($line, mb_strlen($best) + 1), ' ')];
        }

        return preg_match('/^([^:]+?)\s*:(?:\s(.*))?$/su', $line, $match) === 1 ? [trim($match[1]), $match[2] ?? ''] : null;
    }

    /**
     * @return list<string>
     */
    private static function cells(string $value): array
    {
        $cells = [];
        $cell = '';
        $length = strlen($value);
        for ($at = 0; $at < $length; ++$at) {
            if ($value[$at] === '\\' && $at + 1 < $length) {
                $cell .= $value[$at] . $value[++$at];
            } elseif ($value[$at] === '|') {
                $cells[] = trim($cell);
                $cell = '';
            } else {
                $cell .= $value[$at];
            }
        }
        $cells[] = trim($cell);

        return $cells;
    }

    private static function escape(string $value): string
    {
        return str_replace(['\\', "\n"], ['\\\\', '\\n'], $value);
    }

    private static function unescape(string $value): string
    {
        return (string) preg_replace_callback('/\\\\(.)/s', static fn (array $match): string => match ($match[1]) {
            'n' => "\n",
            default => $match[1],
        }, $value);
    }

    /**
     * Every piece of rich text in a stored block, with its schema: text, a table's cells, a field of rich text.
     *
     * @param array<array-key, mixed> $block
     * @param array<string, mixed>    $schema
     */
    private static function htmlOf(array $block, array $schema): string
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        if (TableShape::is($schema)) {
            /** @var array<string, mixed> $data */
            return implode('', array_map(static fn (?string $html): string => '<p>' . ($html ?? '') . '</p>', array_merge([], ...TableShape::grid($data))));
        }
        $html = '';
        foreach (BlockData::properties($schema) as $name => $property) {
            if (ControlKind::of($property) === ControlKind::Html && is_string($data[$name] ?? null)) {
                $html .= $data[$name];
            }
            if (ControlKind::of($property) === ControlKind::Items && is_array($data[$name] ?? null)) {
                foreach ($data[$name] as $item) {
                    $html .= self::htmlOf(['data' => $item], BlockPlaces::items($property));
                }
            }
        }

        return $html;
    }

    /**
     * The formats in rich text that plain text can't keep, by name.
     *
     * @return array<string, Message>
     */
    private static function formats(string $html): array
    {
        $names = [
            'strong' => Message::of('bold'), 'b' => Message::of('bold'), 'em' => Message::of('italics'), 'i' => Message::of('italics'), 'u' => Message::of('underlining'), 's' => Message::of('crossing out'),
            'mark' => Message::of('highlighting'), 'abbr' => Message::of('abbreviations'), 'code' => Message::of('code'), 'kbd' => Message::of('code'), 'sub' => Message::of('subscript and superscript'),
            'sup' => Message::of('subscript and superscript'), 'h2' => Message::of('headings in the text'), 'h3' => Message::of('headings in the text'), 'h4' => Message::of('headings in the text'),
            'h5' => Message::of('headings in the text'), 'h6' => Message::of('headings in the text'), 'blockquote' => Message::of('quotes'), 'q' => Message::of('quotes'), 'cite' => Message::of('quotes'),
            'pre' => Message::of('text kept as typed (pre)'), 'small' => Message::of('small print'),
        ];
        $formats = [];
        $body = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR)->body;
        foreach ($body?->querySelectorAll('*') ?? [] as $element) {
            if (isset($names[$element->localName])) {
                $formats[$names[$element->localName]->text] = $names[$element->localName];
            }
            if ($element->hasAttribute('style')) {
                $formats['colours'] = Message::of('colours');
            }
            if ($element->hasAttribute('lang')) {
                $formats['lang'] = Message::of('the language of a phrase (lang)');
            }
            if ($element->hasAttribute('dir')) {
                $formats['direction'] = Message::of('the direction of a phrase (dir)');
            }
        }

        return $formats;
    }
}
