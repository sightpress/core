<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use SightPress\Core\Block\Contract\TableEdit;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Template\Message;
use SightPress\Core\Content\BlockTypeCatalogue;

/**
 * The page editor's buttons that change the shape of the content without saving it: add a block (or a picture,
 * a column), move one up or down, remove one. The form is sent with the button (`op`: `add:/blocks`,
 * `up:/blocks/2`, `remove:/blocks/0/data/columns/1/blocks/0` …); this applies it to the blocks as they were in the
 * form and says, in words, what changed and where focus goes next.
 */
final readonly class BlockOperation
{
    public const array MOVES = ['up', 'down', 'remove'];

    /**
     * The buttons of a table's grid: on its rows (`row-up:/blocks/0/data/rows/2`), its columns
     * (`column-right:/blocks/0/data/columns/1`) or the whole list (`row-add:/blocks/0/data/rows`). Removing a row or
     * column with text asks first (`…-remove-confirmed` removes it, `keep-…` doesn't).
     */
    public const array TABLE = [
        'row-add', 'row-up', 'row-down', 'row-remove', 'row-remove-confirmed', 'keep-row',
        'column-add', 'column-left', 'column-right', 'column-remove', 'column-remove-confirmed', 'keep-column',
    ];

    /** How much of a row's or column's text the question before removing it quotes. */
    private const int QUOTED = 80;

    public function __construct(private BlockTypeCatalogue $types)
    {
    }

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     * @param string|null                                                         $addType the block type chosen for `add` on a list of blocks
     */
    public function apply(string $locale, array $blocks, string $op, ?string $addType = null): ?OperationResult
    {
        [$action, $pointer] = array_pad(explode(':', $op, 2), 2, '');
        $document = ['blocks' => $blocks];
        if (in_array($action, self::TABLE, true)) {
            return $this->table($locale, $document, $action, $pointer);
        }
        if ($action === 'add') {
            return $this->add($locale, $document, $pointer, $addType);
        }
        if (!in_array($action, self::MOVES, true)) {
            return null;
        }
        $listPointer = Pointer::parent($pointer);
        $list = $this->listAt($document, $listPointer);
        $parts = Pointer::parts($pointer);
        $index = end($parts);
        $items = Pointer::get($document, $listPointer);
        if ($list === null || !is_array($items) || !ctype_digit((string) $index) || !array_key_exists((int) $index, $items)) {
            return null;
        }
        $index = (int) $index;
        $count = count($items);
        $what = $this->describe($list, $items[$index], $index);
        if ($action === 'remove') {
            array_splice($items, $index, 1);

            return $this->result($document, $listPointer, array_values($items), new Message('Removed {what}.', ['what' => $what]), Pointer::id($locale, $listPointer));
        }
        $to = $action === 'up' ? $index - 1 : $index + 1;
        if ($to < 0 || $to >= $count) {
            return null;
        }
        [$items[$index], $items[$to]] = [$items[$to], $items[$index]];
        $items = array_values($items);
        $moved = Pointer::id($locale, $listPointer . '/' . $to);
        $still = $action === 'up' ? $to > 0 : $to < $count - 1;
        $focus = $moved . '-' . ($still ? $action : ($action === 'up' ? 'down' : 'up'));

        return $this->result($document, $listPointer, $items, new Message('Moved {what} {action}. It is now {noun} {to} of {value}.', ['what' => $what, 'action' => $action, 'noun' => Message::of($list['noun']), 'to' => $to + 1, 'value' => (string) $count]), $focus);
    }

    /**
     * @param array<string, mixed> $document
     */
    private function table(string $locale, array $document, string $action, string $pointer): ?OperationResult
    {
        $row = str_starts_with($action, 'row-') || $action === 'keep-row';
        $whole = str_ends_with($action, '-add');
        $parts = Pointer::parts($pointer);
        $index = $whole ? null : array_pop($parts);
        if (array_pop($parts) !== ($row ? 'rows' : 'columns') || ($index !== null && !ctype_digit($index)) || array_pop($parts) !== 'data') {
            return null;
        }
        $block = '/' . implode('/', $parts);
        $at = $block . '/data';
        $stored = Pointer::get($document, $block);
        $type = is_array($stored) && is_string($stored['type'] ?? null) ? $this->types->get($stored['type']) : null;
        $data = is_array($stored) ? ($stored['data'] ?? null) : null;
        if ($type === null || !TableShape::is($type->schema()) || !is_array($data)) {
            return null;
        }
        /** @var array<string, mixed> $data */
        $grid = $at . '/rows';
        $list = $row ? (is_array($data['rows'] ?? null) ? $data['rows'] : []) : (is_array($data['columns'] ?? null) ? $data['columns'] : []);
        $count = count($list);
        if ($whole) {
            if ($count >= ($row ? TableShape::MAX_ROWS : TableShape::MAX_COLUMNS)) {
                return null;
            }
            $data = $row ? TableEdit::addRow($data) : TableEdit::addColumn($data);

            return $row
                ? $this->tableResult($document, $at, $data, new Message('Added row {index} of {count}.', ['index' => $count + 1, 'count' => $count + 1]), Pointer::id($locale, $grid . '/' . $count . '/cells/0/html'))
                : $this->tableResult($document, $at, $data, new Message('Added column {index} of {count}.', ['index' => $count + 1, 'count' => $count + 1]), Pointer::id($locale, $at . '/columns/' . $count));
        }
        $index = (int) $index;
        if ($index >= $count) {
            return null;
        }
        $what = $row ? new Message('row {index}', ['index' => $index + 1]) : BlockFormView::columnName($index, self::heading($list[$index]));
        $id = Pointer::id($locale, $pointer);

        return match ($action) {
            'keep-row', 'keep-column' => $this->tableResult($document, $at, $data, new Message('Kept {what}.', ['what' => $what]), $id . '-remove'),
            'row-remove', 'column-remove', 'row-remove-confirmed', 'column-remove-confirmed' => $this->removal($locale, $document, $at, $data, $row, $index, $count, $what, $action, $pointer),
            default => $this->tableMove($locale, $document, $at, $data, $row, $index, $count, $what, $action, $pointer),
        };
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $data
     */
    private function removal(string $locale, array $document, string $at, array $data, bool $row, int $index, int $count, Message $what, string $action, string $pointer): ?OperationResult
    {
        if ($count < 2) {
            return null;
        }
        $text = $row ? TableEdit::rowText($data, $index) : TableEdit::columnText($data, $index);
        $grid = $at . '/rows';
        if ($text !== '' && !str_ends_with($action, '-confirmed')) {
            $quoted = mb_strlen($text) > self::QUOTED ? rtrim(mb_substr($text, 0, self::QUOTED - 1)) . '…' : $text;
            $question = $row
                ? new Message('There is text in {what}: “{text}”. Remove it?', ['what' => $what, 'text' => $quoted])
                : new Message('There is text in {what}: “{text}”. Remove it, with its cell in every row?', ['what' => $what, 'text' => $quoted]);
            $confirm = new TableConfirmation(
                $grid,
                Pointer::id($locale, $grid) . '-confirm',
                $question,
                ($row ? 'row' : 'column') . '-remove-confirmed:' . $pointer,
                new Message('Remove {what}', ['what' => $what]),
                'keep-' . ($row ? 'row' : 'column') . ':' . $pointer,
                new Message('Keep {what}', ['what' => $what]),
            );
            $blocks = $document['blocks'] ?? [];
            /** @var list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks */
            return new OperationResult($blocks, $question, $confirm->id, $confirm);
        }
        $data = $row ? TableEdit::removeRow($data, $index) : TableEdit::removeColumn($data, $index);

        return $this->tableResult($document, $at, $data, $row
            ? new Message('Removed {what}. The table has {count, plural, one {1 row} other {# rows}} now.', ['what' => $what, 'count' => $count - 1])
            : new Message('Removed {what}. The table has {count, plural, one {1 column} other {# columns}} now.', ['what' => $what, 'count' => $count - 1]), Pointer::id($locale, $grid));
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $data
     */
    private function tableMove(string $locale, array $document, string $at, array $data, bool $row, int $index, int $count, Message $what, string $action, string $pointer): ?OperationResult
    {
        $back = in_array($action, ['row-up', 'column-left'], true);
        $to = $back ? $index - 1 : $index + 1;
        if ($to < 0 || $to >= $count) {
            return null;
        }
        $data = $row ? TableEdit::moveRow($data, $index, $to) : TableEdit::moveColumn($data, $index, $to);
        $verb = explode('-', $action, 2)[1];
        $still = $back ? $to > 0 : $to < $count - 1;
        $opposite = ['up' => 'down', 'down' => 'up', 'left' => 'right', 'right' => 'left'][$verb];
        $focus = Pointer::id($locale, Pointer::parent($pointer) . '/' . $to) . '-' . ($still ? $verb : $opposite);
        $message = match ($verb) {
            'up' => new Message('Moved {what} up. It is now row {to} of {count}.', ['what' => $what, 'to' => $to + 1, 'count' => $count]),
            'down' => new Message('Moved {what} down. It is now row {to} of {count}.', ['what' => $what, 'to' => $to + 1, 'count' => $count]),
            'left' => new Message('Moved {what} left. It is now column {to} of {count}.', ['what' => $what, 'to' => $to + 1, 'count' => $count]),
            default => new Message('Moved {what} right. It is now column {to} of {count}.', ['what' => $what, 'to' => $to + 1, 'count' => $count]),
        };

        return $this->tableResult($document, $at, $data, $message, $focus);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $data
     */
    private function tableResult(array $document, string $at, array $data, Message $message, string $focus): OperationResult
    {
        $blocks = Pointer::set($document, $at, $data)['blocks'] ?? [];
        /** @var list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks */
        return new OperationResult(array_values($blocks), new Message('{change} Save the page to keep this change.', ['change' => $message]), $focus);
    }

    private static function heading(mixed $column): string
    {
        return is_array($column) && is_string($column['heading'] ?? null) ? trim($column['heading']) : '';
    }

    /**
     * @param array<string, mixed> $document
     */
    private function add(string $locale, array $document, string $pointer, ?string $addType): ?OperationResult
    {
        $list = $this->listAt($document, $pointer);
        $items = Pointer::get($document, $pointer);
        $items = is_array($items) ? array_values($items) : [];
        if ($list === null) {
            return null;
        }
        if ($list['blocks']) {
            $type = $addType === null ? null : $this->types->get($addType);
            if ($type === null) {
                return null;
            }
            $items[] = BlockData::blank($type);
            $message = new Message('Added a {label} block. It is {noun} {items} of {items2}.', ['label' => Message::of($type->label()), 'noun' => Message::of($list['noun']), 'items' => (string) count($items), 'items2' => (string) count($items)]);
        } else {
            $items[] = BlockData::skeleton($list['schema']) ?? [];
            $message = new Message('Added {noun} {items} of {items2}.', ['noun' => Message::of($list['noun']), 'items' => (string) count($items), 'items2' => (string) count($items)]);
        }

        return $this->result($document, $pointer, $items, $message, Pointer::id($locale, $pointer . '/' . (count($items) - 1)));
    }

    /**
     * @param array<string, mixed> $document
     * @param list<mixed>          $items
     */
    private function result(array $document, string $listPointer, array $items, string|Message $message, string $focus): OperationResult
    {
        $blocks = Pointer::set($document, $listPointer, $items)['blocks'] ?? [];
        /** @var list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks */
        return new OperationResult(array_values($blocks), new Message('{change} Save the page to keep this change.', ['change' => Message::of($message)]), $focus);
    }

    /**
     * @param array{blocks: bool, schema: array<string, mixed>, noun: string} $list
     */
    private function describe(array $list, mixed $item, int $index): Message
    {
        if (!$list['blocks']) {
            return new Message('{noun} {index}', ['noun' => Message::of($list['noun']), 'index' => $index + 1]);
        }
        $type = is_array($item) && is_string($item['type'] ?? null) ? $this->types->get($item['type']) : null;

        return new Message('block {index} ({unknown})', ['index' => $index + 1, 'unknown' => $type?->label() ?? 'unknown']);
    }

    /**
     * What the list at the pointer holds: blocks, or items of a block's own schema (pictures, columns).
     *
     * @param array<string, mixed> $document
     *
     * @return array{blocks: bool, schema: array<string, mixed>, noun: string}|null
     */
    private function listAt(array $document, string $pointer): ?array
    {
        $parts = Pointer::parts($pointer);
        if (array_shift($parts) !== 'blocks') {
            return null;
        }
        $list = ['blocks' => true, 'schema' => [], 'noun' => 'block'];
        $at = '/blocks';
        while ($parts !== []) {
            $index = array_shift($parts);
            $at .= '/' . $index;
            $schema = $list['schema'];
            if ($list['blocks']) {
                $block = Pointer::get($document, $at);
                $type = is_array($block) && is_string($block['type'] ?? null) ? $this->types->get($block['type']) : null;
                if ($type === null || array_shift($parts) !== 'data') {
                    return null;
                }
                $at .= '/data';
                $schema = $type->schema();
            }
            $name = array_shift($parts);
            $property = $name === null ? null : (BlockData::properties($schema)[$name] ?? null);
            if ($property === null) {
                return null;
            }
            $at .= '/' . $name;
            $kind = ControlKind::of($property);
            if ($kind === ControlKind::Blocks) {
                $list = ['blocks' => true, 'schema' => [], 'noun' => 'block'];
            } elseif ($kind === ControlKind::Items) {
                $items = is_array($property['items'] ?? null) ? $property['items'] : [];
                /** @var array<string, mixed> $items */
                $list = ['blocks' => false, 'schema' => $items, 'noun' => mb_strtolower(is_string($items['title'] ?? null) ? $items['title'] : 'item')];
            } else {
                return null;
            }
        }

        return $list;
    }
}
