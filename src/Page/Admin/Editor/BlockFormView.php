<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use SightPress\Core\Block\Contract\BlockSchema;
use SightPress\Core\Block\Contract\BlockStyleChoices;
use SightPress\Core\Block\Contract\BlockStyleLabels;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Block\Contract\TextDetails;
use SightPress\Core\Template\Message;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\PageContent;
use SightPress\Module\Block\BlockType;

/**
 * What the page editor shows for a list of blocks: one fieldset per block, with a legend that says where it is
 * ("Block 2 of 5: Image"), a control for each field of its schema, the buttons that move or remove it, and its
 * errors. Lists inside a block (the pictures of a gallery, the columns and their blocks) get fieldsets of their
 * own. A block type with looks (variants and shared options, ADR-0064) also gets a choice for each of them. Every
 * node has the JSON Pointer of what it shows, its form name and the `id` errors and publish checks link to.
 *
 * Errors are given by pointer; one that isn't about a field shown here goes to the nearest block or list above it.
 */
final readonly class BlockFormView
{
    /** The keys of a node that hold the nodes inside it. */
    private const array CHILDREN = ['blocks', 'controls', 'styles', 'items', 'columns', 'rows', 'cells'];

    public function __construct(
        private BlockTypeCatalogue $types,
        private MediaChoices $media,
        private TextDetails $details,
    ) {
    }

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     * @param array<string, string|Message>                                            $errors   pointer (`/blocks/2/data/alt`) => message
     * @param array<string, string>                                               $previews pointer of a block => its HTML
     * @param TableConfirmation|null                                              $confirm  a question to show in the table grid it is about
     */
    public function build(string $locale, array $blocks, array $errors = [], array $previews = [], ?TableConfirmation $confirm = null): EditorBlocks
    {
        $this->media->preloadBlocks($blocks);
        $list = $this->blockList($locale, '/blocks', $blocks, 'Blocks', PageContent::MAX_BLOCKS, true, $previews);
        if ($confirm !== null) {
            $list = self::ask($list, $confirm);
        }
        $known = [];
        self::collect($list, $known);
        $assigned = [];
        foreach ($errors as $pointer => $message) {
            $target = (string) $pointer;
            while ($target !== '' && !isset($known[$target])) {
                $target = Pointer::parent($target);
            }
            $assigned[$target === '' ? '/blocks' : $target][] = $message;
        }
        $summary = [];
        $list = self::assign($list, $assigned, $summary);

        return new EditorBlocks($list, $summary);
    }

    /**
     * The block types that can be added, by name: inside another block, only blocks without lists of their own.
     *
     * @return array<string, string> name => label
     */
    public function addable(bool $topLevel): array
    {
        $choices = [];
        foreach ($this->types->all() as $name => $type) {
            if ($topLevel || !self::holdsBlocks($type->schema())) {
                $choices[$name] = $type->label();
            }
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);

        return $choices;
    }

    /**
     * @param list<mixed>           $blocks
     * @param array<string, string> $previews
     *
     * @return array<string, mixed>
     */
    private function blockList(string $locale, string $pointer, array $blocks, string $label, int $max, bool $topLevel, array $previews): array
    {
        $views = [];
        $count = count($blocks);
        foreach (array_values($blocks) as $index => $block) {
            $views[] = $this->block($locale, $pointer . '/' . $index, is_array($block) ? $block : [], $index, $count, $previews);
        }

        return [
            'kind' => ControlKind::Blocks->value,
            'pointer' => $pointer,
            'id' => Pointer::id($locale, $pointer),
            'name' => Pointer::name($pointer),
            'label' => $label,
            'blocks' => $views,
            'can_add' => $count < $max,
            'add_choices' => $this->addable($topLevel),
            'top_level' => $topLevel,
            'errors' => [],
        ];
    }

    /**
     * @param array<array-key, mixed> $block
     * @param array<string, string>   $previews
     *
     * @return array<string, mixed>
     */
    private function block(string $locale, string $pointer, array $block, int $index, int $count, array $previews): array
    {
        $name = is_string($block['type'] ?? null) ? $block['type'] : '';
        $type = $this->types->get($name);
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $label = $type?->label() ?? new Message('Unknown block "{name}"', ['name' => $name]);

        return [
            'kind' => 'block',
            'pointer' => $pointer,
            'id' => Pointer::id($locale, $pointer),
            'name' => Pointer::name($pointer),
            'type' => $name,
            'version' => is_int($block['version'] ?? null) ? $block['version'] : ($type?->version() ?? 1),
            'label' => $label,
            'legend' => new Message('Block {index} of {value}: {label}', ['index' => $index + 1, 'value' => (string) $count, 'label' => $label]),
            'short' => new Message('block {index}, {label}', ['index' => $index + 1, 'label' => $label]),
            'moves' => self::moves($index, $count, true),
            'controls' => match (true) {
                $type === null => [],
                TableShape::is($type->schema()) => $this->table($locale, $pointer . '/data', $type->schema(), $data, $previews),
                default => $this->withDetails($name, $this->controls($locale, $pointer . '/data', $type->schema(), $data, $previews)),
            },
            'styles' => $this->styles($locale, $pointer, $name, $block['styles'] ?? null),
            'kept' => $type === null ? json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'preview' => $previews[$pointer] ?? null,
            'errors' => [],
        ];
    }

    /**
     * A table's fields: the caption and the row headings choice, then its columns and rows as one grid
     * ({@see ControlKind::Table}). Every row shows one cell per column, so a short row is filled with empty ones.
     *
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     * @param array<string, string>   $previews
     *
     * @return list<array<string, mixed>>
     */
    private function table(string $locale, string $pointer, array $schema, array $data, array $previews): array
    {
        $properties = BlockData::properties($schema);
        $controls = [];
        foreach (['caption', 'row_headings'] as $name) {
            $controls[] = $this->control($locale, $pointer . '/' . $name, $name, $properties[$name], $data[$name] ?? null, false, $previews);
        }
        /** @var array<string, mixed> $columnSchema */
        $columnSchema = $properties['columns']['items'];
        $columnFields = BlockData::properties($columnSchema);
        $columnList = is_array($data['columns'] ?? null) ? array_values($data['columns']) : [];
        $columnCount = count($columnList);
        $columns = [];
        $headings = [];
        foreach ($columnList as $index => $column) {
            $column = is_array($column) ? $column : [];
            $at = $pointer . '/columns/' . $index;
            $heading = is_string($column['heading'] ?? null) ? trim($column['heading']) : '';
            $headings[] = $heading;
            $headingControl = $this->control($locale, $at . '/heading', 'heading', $columnFields['heading'], $column['heading'] ?? null, false, $previews);
            $align = $this->control($locale, $at . '/align', 'align', $columnFields['align'], $column['align'] ?? null, false, $previews);
            $columns[] = [
                'kind' => 'column',
                'pointer' => $at,
                'id' => Pointer::id($locale, $at),
                'name' => Pointer::name($at),
                'number' => $index + 1,
                'label' => new Message('Column {index}', ['index' => $index + 1]),
                'heading' => $heading,
                'short' => self::columnName($index, $heading),
                'controls' => [
                    ['label' => new Message('Heading of column {index}', ['index' => $index + 1])] + $headingControl,
                    ['label' => new Message('Line up the text of column {index}', ['index' => $index + 1])] + $align,
                ],
                'moves' => array_keys(array_filter(['left' => $index > 0, 'right' => $index < $columnCount - 1, 'remove' => $columnCount > 1])),
                'errors' => [],
            ];
        }
        /** @var array<string, mixed> $rowSchema */
        $rowSchema = $properties['rows']['items'];
        /** @var array<string, mixed> $cellSchema */
        $cellSchema = BlockData::properties($rowSchema)['cells']['items'];
        $cellField = BlockData::properties($cellSchema)['html'];
        $rowList = is_array($data['rows'] ?? null) ? array_values($data['rows']) : [];
        $rowCount = count($rowList);
        $rows = [];
        foreach ($rowList as $index => $row) {
            $at = $pointer . '/rows/' . $index;
            $cells = is_array($row) && is_array($row['cells'] ?? null) ? array_values($row['cells']) : [];
            $cellControls = [];
            foreach ($headings as $column => $heading) {
                $cell = is_array($cells[$column] ?? null) ? $cells[$column] : [];
                $cellControls[] = ['label' => new Message('Row {row}, {column}', ['row' => $index + 1, 'column' => $heading === '' ? new Message('column {index}', ['index' => $column + 1]) : $heading])]
                    + $this->control($locale, $at . '/cells/' . $column . '/html', 'html', $cellField, $cell['html'] ?? null, false, $previews);
            }
            $rows[] = [
                'kind' => 'row',
                'pointer' => $at,
                'id' => Pointer::id($locale, $at),
                'name' => Pointer::name($at),
                'number' => $index + 1,
                'label' => new Message('Row {index}', ['index' => $index + 1]),
                'short' => new Message('row {index}', ['index' => $index + 1]),
                'cells' => $cellControls,
                'moves' => array_keys(array_filter(['up' => $index > 0, 'down' => $index < $rowCount - 1, 'remove' => $rowCount > 1])),
                'errors' => [],
            ];
        }
        $at = $pointer . '/rows';
        $controls[] = [
            'kind' => ControlKind::Table->value,
            'pointer' => $at,
            'id' => Pointer::id($locale, $at),
            'name' => Pointer::name($at),
            'label' => new Message('Columns and rows'),
            'size' => new Message('{columns, plural, one {1 column} other {# columns}} and {rows, plural, one {1 row} other {# rows}}', ['columns' => $columnCount, 'rows' => $rowCount]),
            'columns' => $columns,
            'rows' => $rows,
            'add_row' => $rowCount < TableShape::MAX_ROWS ? 'row-add:' . $at : null,
            'add_column' => $columnCount < TableShape::MAX_COLUMNS ? 'column-add:' . $pointer . '/columns' : null,
            'errors' => [],
        ];

        return $controls;
    }

    /**
     * "column Opens", or "column 2" while it has no heading.
     */
    public static function columnName(int $index, string $heading): Message
    {
        return $heading === '' ? new Message('column {index}', ['index' => $index + 1]) : new Message('column {heading}', ['heading' => $heading]);
    }

    /**
     * The text fields of a block that can hold details say so, also those of its items, so the editor gets an
     * "Insert detail" button for them.
     *
     * @param list<array<string, mixed>> $controls
     *
     * @return list<array<string, mixed>>
     */
    private function withDetails(string $type, array $controls): array
    {
        if (!$this->details->offeredIn($type)) {
            return $controls;
        }
        foreach ($controls as $index => $control) {
            $controls[$index]['details'] = in_array($control['kind'], [ControlKind::Text->value, ControlKind::Textarea->value, ControlKind::Html->value], true);
            /** @var list<array<string, mixed>> $items */
            $items = is_array($control['items'] ?? null) ? $control['items'] : [];
            foreach ($items as $at => $item) {
                /** @var list<array<string, mixed>> $inside */
                $inside = $item['controls'];
                $items[$at]['controls'] = $this->withDetails($type, $inside);
            }
            if ($items !== []) {
                $controls[$index]['items'] = $items;
            }
        }

        return $controls;
    }

    /**
     * One choice for each look the block type offers: always set, the default first.
     *
     * @return list<array<string, mixed>>
     */
    private function styles(string $locale, string $pointer, string $type, mixed $stored): array
    {
        $styles = $this->types->stylesOf($type);
        if ($styles === null) {
            return [];
        }
        $chosen = BlockStyleChoices::clean($styles, $stored);
        $controls = [];
        foreach (array_keys(BlockStyleChoices::choices($styles)) as $key) {
            $at = $pointer . '/styles/' . $key;
            $choices = BlockStyleLabels::values($styles, $key);
            $controls[] = [
                'kind' => ControlKind::Select->value,
                'pointer' => $at,
                'id' => Pointer::id($locale, $at),
                'name' => Pointer::name($at),
                'label' => BlockStyleLabels::choice($key),
                'hint' => BlockStyleLabels::hint($key),
                'required' => true,
                'errors' => [],
                'value' => $chosen[$key] ?? (string) array_key_first($choices),
                'checked' => false,
                'maxlength' => null,
                'choices' => $choices,
            ];
        }

        return $controls;
    }

    /**
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     * @param array<string, string>   $previews
     *
     * @return list<array<string, mixed>>
     */
    private function controls(string $locale, string $pointer, array $schema, array $data, array $previews): array
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $controls = [];
        foreach (BlockData::properties($schema) as $name => $property) {
            $controls[] = $this->control($locale, $pointer . '/' . $name, $name, $property, $data[$name] ?? null, in_array($name, $required, true), $previews);
        }

        return $controls;
    }

    /**
     * @param array<string, mixed>  $schema
     * @param array<string, string> $previews
     *
     * @return array<string, mixed>
     */
    private function control(string $locale, string $pointer, string $name, array $schema, mixed $value, bool $required, array $previews): array
    {
        $kind = ControlKind::of($schema);
        $label = self::label($schema, $name);
        $hint = is_string($schema['description'] ?? null) ? $schema['description'] : null;
        if ($kind === ControlKind::Blocks) {
            $max = $schema['maxItems'] ?? PageContent::MAX_BLOCKS;

            return ['hint' => $hint] + $this->blockList($locale, $pointer, is_array($value) ? array_values($value) : [], $label, is_int($max) ? $max : PageContent::MAX_BLOCKS, false, $previews);
        }
        $control = [
            'kind' => $kind->value,
            'pointer' => $pointer,
            'id' => Pointer::id($locale, $pointer),
            'name' => Pointer::name($pointer),
            'label' => $label,
            'hint' => $hint,
            'required' => $required,
            'errors' => [],
        ];
        if ($kind === ControlKind::Items) {
            return $control + $this->items($locale, $pointer, $schema, is_array($value) ? array_values($value) : [], $label, $previews);
        }
        $maxLength = $schema['maxLength'] ?? null;

        return $control + [
            'value' => is_scalar($value) && !is_bool($value) ? (string) $value : '',
            'checked' => $value === true,
            'maxlength' => is_int($maxLength) ? $maxLength : null,
            // Inline rich text (a table cell) is a line or two, not a whole text.
            'inline' => $kind === ControlKind::Html && ($schema['format'] ?? null) === BlockSchema::FORMAT_INLINE,
            'choices' => match ($kind) {
                ControlKind::Select => self::selectChoices($schema),
                ControlKind::Media => $this->media->for(is_string($schema['format'] ?? null) ? $schema['format'] : '', is_int($value) ? $value : null),
                default => [],
            },
        ];
    }

    /**
     * @param array<string, mixed>  $schema
     * @param list<mixed>           $items
     * @param array<string, string> $previews
     *
     * @return array<string, mixed>
     */
    private function items(string $locale, string $pointer, array $schema, array $items, string $label, array $previews): array
    {
        $itemSchema = is_array($schema['items'] ?? null) ? $schema['items'] : [];
        /** @var array<string, mixed> $itemSchema */
        $noun = is_string($itemSchema['title'] ?? null) ? $itemSchema['title'] : 'Item';
        $min = $schema['minItems'] ?? 0;
        $max = $schema['maxItems'] ?? PHP_INT_MAX;
        $count = count($items);
        $views = [];
        foreach ($items as $index => $item) {
            $at = $pointer . '/' . $index;
            $moves = self::moves($index, $count, $count > (is_int($min) ? $min : 0));
            $views[] = [
                'kind' => 'item',
                'pointer' => $at,
                'id' => Pointer::id($locale, $at),
                'name' => Pointer::name($at),
                'legend' => new Message('{noun} {index} of {value}', ['noun' => Message::of($noun), 'index' => $index + 1, 'value' => (string) $count]),
                'short' => new Message('{noun} {index}', ['noun' => Message::of($noun)->lowerFirst(), 'index' => $index + 1]),
                'moves' => $moves,
                'controls' => $this->controls($locale, $at, $itemSchema, is_array($item) ? $item : [], $previews),
                'errors' => [],
            ];
        }

        return [
            'items' => $views,
            'noun' => $noun,
            'can_add' => $count < (is_int($max) ? $max : PHP_INT_MAX),
            'list_label' => $label,
        ];
    }

    /**
     * @return list<string>
     */
    private static function moves(int $index, int $count, bool $removable): array
    {
        return array_keys(array_filter([
            'up' => $index > 0,
            'down' => $index < $count - 1,
            'remove' => $removable,
        ]));
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, string>
     */
    private static function selectChoices(array $schema): array
    {
        $labels = is_array($schema['enumLabels'] ?? null) ? $schema['enumLabels'] : [];
        $choices = [];
        foreach (ControlKind::choices($schema) as $choice) {
            $choices[(string) $choice] = is_string($labels[$choice] ?? null) ? $labels[$choice] : (is_int($choice) ? (string) $choice : self::humanise($choice));
        }

        return $choices;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function label(array $schema, string $name): string
    {
        return is_string($schema['title'] ?? null) && $schema['title'] !== '' ? $schema['title'] : self::humanise($name);
    }

    private static function humanise(string $name): string
    {
        return ucfirst(str_replace(['_', '-'], ' ', $name));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function holdsBlocks(array $schema): bool
    {
        foreach (BlockData::properties($schema) as $property) {
            $kind = ControlKind::of($property);
            $items = is_array($property['items'] ?? null) ? $property['items'] : [];
            /** @var array<string, mixed> $items */
            if ($kind === ControlKind::Blocks || $kind === ControlKind::Items && self::holdsBlocks($items)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, true>  $known
     */
    private static function collect(array $node, array &$known): void
    {
        if (is_string($node['pointer'] ?? null)) {
            $known[$node['pointer']] = true;
        }
        foreach (self::CHILDREN as $children) {
            foreach (is_array($node[$children] ?? null) ? $node[$children] : [] as $child) {
                if (is_array($child)) {
                    /** @var array<string, mixed> $child */
                    self::collect($child, $known);
                }
            }
        }
    }

    /**
     * Puts the question in the grid it is about.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private static function ask(array $node, TableConfirmation $confirm): array
    {
        if (($node['kind'] ?? null) === ControlKind::Table->value && ($node['pointer'] ?? null) === $confirm->table) {
            $node['confirm'] = $confirm;
        }
        foreach (['blocks', 'controls', 'items'] as $children) {
            if (is_array($node[$children] ?? null)) {
                /** @var list<array<string, mixed>> $list */
                $list = $node[$children];
                $node[$children] = array_map(static fn (array $child): array => self::ask($child, $confirm), $list);
            }
        }

        return $node;
    }

    /**
     * Gives every node its errors and lists them, in the order of the page, for the error summary.
     *
     * @param array<string, mixed>              $node
     * @param array<string, list<string|Message>> $assigned
     * @param list<array{id: string, message: string|Message}> $summary
     *
     * @return array<string, mixed>
     */
    private static function assign(array $node, array $assigned, array &$summary): array
    {
        $pointer = is_string($node['pointer'] ?? null) ? $node['pointer'] : '';
        $id = is_string($node['id'] ?? null) ? $node['id'] : '';
        $node['errors'] = $assigned[$pointer] ?? [];
        $about = $node['legend'] ?? $node['label'] ?? null;
        foreach ($node['errors'] as $message) {
            $summary[] = ['id' => $id, 'message' => is_string($about) || $about instanceof Message ? new Message('{about}: {problem}', ['about' => Message::of($about), 'problem' => Message::of($message)]) : $message];
        }
        foreach (self::CHILDREN as $children) {
            if (is_array($node[$children] ?? null)) {
                $node[$children] = array_map(
                    static function (mixed $child) use ($assigned, &$summary): mixed {
                        /** @var array<string, mixed> $child */
                        return is_array($child) ? self::assign($child, $assigned, $summary) : $child;
                    },
                    $node[$children],
                );
            }
        }

        return $node;
    }
}
