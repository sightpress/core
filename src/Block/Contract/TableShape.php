<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

use SightPress\Core\Template\Message;

/**
 * The shape of a table (ADR-0093): a caption, 1 to 12 columns each with a heading, and 1 to 100 rows with exactly one
 * cell per column. The schema can say most of it, but not that every row has as many cells as there are columns
 * (core's JSON Schema subset compares no fields), so everything that writes a table checks it here: the block on
 * save, the block view, and later the page editors.
 *
 * An empty cell is a cell without `html` (`{}`), so the cells after it keep their place.
 */
final class TableShape
{
    public const int MAX_COLUMNS = 12;

    public const int MAX_ROWS = 100;

    public const int MAX_CAPTION = 300;

    public const int MAX_HEADING = 200;

    public const int MAX_CELL = 2_000;

    /** How a column's text lines up; `start` is the default and isn't stored. */
    public const array ALIGNS = ['start', 'center', 'end'];

    /**
     * The stored data of a table. The caption and headings aren't required, so an unfinished table can be saved as
     * a draft; the table's accessibility checks keep it from being published.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['columns', 'rows'],
            'properties' => [
                'caption' => [
                    'type' => 'string',
                    'maxLength' => self::MAX_CAPTION,
                    'title' => 'Table caption',
                    'description' => 'The table’s name, shown above it. Screen readers read it first.',
                ],
                'row_headings' => [
                    'type' => 'boolean',
                    'title' => 'The first cell of each row is the row’s heading',
                ],
                'columns' => [
                    'type' => 'array',
                    'title' => 'Columns',
                    'minItems' => 1,
                    'maxItems' => self::MAX_COLUMNS,
                    'items' => [
                        'type' => 'object',
                        'title' => 'Column',
                        'additionalProperties' => false,
                        'properties' => [
                            'heading' => ['type' => 'string', 'maxLength' => self::MAX_HEADING, 'title' => 'Column heading'],
                            'align' => [
                                'type' => 'string',
                                'enum' => ['center', 'end'],
                                'enumLabels' => ['center' => 'Centre', 'end' => 'At the end of the line'],
                                'title' => 'Line up the text',
                            ],
                        ],
                    ],
                ],
                'rows' => [
                    'type' => 'array',
                    'title' => 'Rows',
                    'minItems' => 1,
                    'maxItems' => self::MAX_ROWS,
                    'items' => [
                        'type' => 'object',
                        'title' => 'Row',
                        'additionalProperties' => false,
                        'required' => ['cells'],
                        'properties' => [
                            'cells' => [
                                'type' => 'array',
                                'title' => 'Cells',
                                'maxItems' => self::MAX_COLUMNS,
                                'items' => [
                                    'type' => 'object',
                                    'title' => 'Cell',
                                    'additionalProperties' => false,
                                    'properties' => [
                                        'html' => [
                                            'type' => 'string',
                                            'contentMediaType' => BlockSchema::HTML,
                                            'format' => BlockSchema::FORMAT_INLINE,
                                            'maxLength' => self::MAX_CELL,
                                            'title' => 'Cell',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Whether a block schema is the table's, for the editors that show a table as a grid.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function is(array $schema): bool
    {
        return $schema === self::schema();
    }

    /**
     * A new table: 2 columns and 2 rows, all empty.
     *
     * @return array{columns: list<array<string, mixed>>, rows: list<array{cells: list<array<string, mixed>>}>}
     */
    public static function blank(): array
    {
        return ['columns' => [[], []], 'rows' => [['cells' => [[], []]], ['cells' => [[], []]]]];
    }

    /**
     * What is wrong with the table's shape, by JSON Pointer in its data. Checks only what {@see schema()} can't, so
     * run the schema first; data the schema refuses gives no problems here.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, Message>
     */
    public static function problems(array $data): array
    {
        $columns = $data['columns'] ?? null;
        $rows = $data['rows'] ?? null;
        if (!is_array($columns) || !is_array($rows)) {
            return [];
        }
        $count = count($columns);
        $problems = [];
        foreach (array_values($rows) as $index => $row) {
            $cells = is_array($row) && is_array($row['cells'] ?? null) ? count($row['cells']) : 0;
            if ($cells !== $count) {
                $problems['/rows/' . $index . '/cells'] = new Message(
                    'Row {row} needs {count, plural, one {1 cell} other {# cells}}, one for each column, but it has {cells}.',
                    ['count' => $count, 'row' => $index + 1, 'cells' => $cells],
                );
            }
        }

        return $problems;
    }

    /**
     * The cells of each row as a grid with exactly one place per column, for showing a table: a short row gets empty
     * cells at its end (null) and a long one loses the extra ones, so no cell moves to another column.
     *
     * @param array<string, mixed> $data
     *
     * @return list<list<string|null>> rows of cell HTML, null for an empty cell: rich text that RichTextSanitizer cleaned
     *                                  when the block was saved
     *
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function grid(array $data): array
    {
        $columns = is_array($data['columns'] ?? null) ? count($data['columns']) : 0;
        $grid = [];
        foreach (is_array($data['rows'] ?? null) ? array_values($data['rows']) : [] as $row) {
            $cells = is_array($row) && is_array($row['cells'] ?? null) ? array_values($row['cells']) : [];
            $line = [];
            for ($column = 0; $column < $columns; ++$column) {
                $cell = $cells[$column] ?? null;
                $html = is_array($cell) ? ($cell['html'] ?? null) : null;
                $line[] = is_string($html) && $html !== '' ? $html : null;
            }
            $grid[] = $line;
        }

        return $grid;
    }
}
