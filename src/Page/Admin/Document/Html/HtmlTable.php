<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Html;

use Dom\Element;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Template\Message;

/**
 * A table as a real `<table>` in the HTML editor (ADR-0095, page-editors.md *Tables in each editor*). It is taken apart
 * here and each cell is kept on its own, never cleaned as a whole table. `scope`, the region and the caption's id are
 * added when the page is shown, so they aren't written and are ignored when pasted. The heading row is the `<thead>`
 * row or a first row made only of `<th>`; without one the headings are left empty (a row of data is never turned
 * into headings). Row headings are on when every body row starts with `<th>`. Alignment is `align` on the heading
 * cell; a pasted `style="text-align"` is read too, `left` and `right` by the table's direction. Merged cells, nested
 * tables, a second heading row and a mix of rows with and without a heading cell are errors that name the cell.
 * `<tfoot>` rows become ordinary last rows.
 */
final readonly class HtmlTable
{
    public function __construct(private HtmlCleaning $cleaning = new HtmlCleaning())
    {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function write(array $data): string
    {
        $columns = is_array($data['columns'] ?? null) ? array_values($data['columns']) : [];
        $caption = is_string($data['caption'] ?? null) ? $data['caption'] : '';
        $lines = ['<table>'];
        if ($caption !== '') {
            $lines[] = '<caption>' . self::text($caption) . '</caption>';
        }
        $headings = '';
        foreach ($columns as $column) {
            $column = is_array($column) ? $column : [];
            $align = is_string($column['align'] ?? null) && in_array($column['align'], ['center', 'end'], true) ? ' align="' . $column['align'] . '"' : '';
            $headings .= '<th' . $align . '>' . self::text(is_string($column['heading'] ?? null) ? $column['heading'] : '') . '</th>';
        }
        if ($columns !== []) {
            $lines[] = '<thead><tr>' . $headings . '</tr></thead>';
        }
        $rowHeadings = ($data['row_headings'] ?? false) === true;
        $lines[] = '<tbody>';
        /** @var array<string, mixed> $grid */
        $grid = $data;
        foreach (TableShape::grid($grid) as $cells) {
            $row = '<tr>';
            foreach ($cells as $index => $html) {
                $tag = $index === 0 && $rowHeadings ? 'th' : 'td';
                $row .= '<' . $tag . '>' . ($html ?? '') . '</' . $tag . '>';
            }
            $lines[] = $row . '</tr>';
        }
        $lines[] = '</tbody>';
        $lines[] = '</table>';

        return implode("\n", $lines);
    }

    /**
     * @return array{array<string, mixed>, list<DocumentProblem>, list<Message>} the table's data, what is wrong, what is taken out
     */
    public function read(Element $table, int $line, Message $block): array
    {
        $problems = [];
        $removed = [];
        $data = [];
        $caption = array_find(iterator_to_array($table->children), static fn (Element $child): bool => $child->localName === 'caption');
        if ($caption !== null) {
            $data['caption'] = trim((string) preg_replace('/\s+/u', ' ', (string) $caption->textContent));
            if ($caption->childElementCount > 0) {
                $removed[] = new Message('{block}: a caption is plain text, so its formatting was taken out.', ['block' => $block]);
            }
        }
        $sections = ['thead' => [], 'tbody' => [], 'tfoot' => []];
        foreach ($table->children as $section) {
            if (isset($sections[$section->localName])) {
                foreach ($section->children as $row) {
                    if ($row->localName === 'tr') {
                        $sections[$section->localName][] = $row;
                    }
                }
            }
        }
        if (count($sections['thead']) > 1) {
            $problems[] = new DocumentProblem($line, new Message('A table can have only one heading row, but this one has {count} in its <thead>. Make the others ordinary rows.', ['count' => count($sections['thead'])]), $block);
        }
        if ($sections['tfoot'] !== []) {
            $removed[] = new Message('{block}: the rows of the table’s <tfoot> became its last rows.', ['block' => $block]);
        }
        $rows = [...$sections['tbody'], ...$sections['tfoot']];
        $header = $sections['thead'][0] ?? null;
        if ($header === null && $rows !== [] && array_all(iterator_to_array($rows[0]->children), static fn (Element $cell): bool => $cell->localName === 'th')) {
            $header = array_shift($rows);
        }
        $rtl = strtolower((string) $table->closest('[dir]')?->getAttribute('dir')) === 'rtl';
        $columns = [];
        foreach ($header === null ? [] : $header->children as $index => $cell) {
            $problems = [...$problems, ...self::merged($cell, 0, $index, $line, $block)];
            $heading = trim((string) preg_replace('/\s+/u', ' ', (string) $cell->textContent));
            $align = self::align($cell, $rtl);
            $columns[] = ($heading === '' ? [] : ['heading' => $heading]) + ($align === null ? [] : ['align' => $align]);
            if ($cell->childElementCount > 0) {
                $removed[] = new Message('{block}: a column heading is plain text, so its formatting was taken out.', ['block' => $block]);
            }
        }
        $count = $header === null ? count($rows === [] ? [] : iterator_to_array($rows[0]->children)) : count($columns);
        if ($header === null) {
            $columns = array_fill(0, $count, []);
        }
        $starts = array_map(static fn (Element $row): bool => $row->firstElementChild?->localName === 'th', $rows);
        if (in_array(true, $starts, true) && in_array(false, $starts, true)) {
            $problems[] = new DocumentProblem($line, new Message('Some rows start with a heading cell (<th>) and some don’t. Start every row with one, so its first cell names the row, or none.'), $block);
        }
        $data['row_headings'] = $rows !== [] && !in_array(false, $starts, true);
        if ($data['row_headings'] === false) {
            unset($data['row_headings']);
        }
        $data['columns'] = $columns;
        $data['rows'] = [];
        foreach ($rows as $number => $row) {
            $cells = [];
            $merged = false;
            foreach ($row->children as $index => $cell) {
                $spans = self::merged($cell, $number + 1, $index, $line, $block);
                $merged = $merged || $spans !== [];
                $problems = [...$problems, ...$spans];
                if ($cell->querySelector('table') !== null) {
                    $problems[] = new DocumentProblem($line, new Message('Row {row}, column {column} has a table inside it. Tables can’t be put inside tables: make it a table of its own.', ['row' => $number + 1, 'column' => $index + 1]), $block);
                }
                $html = trim($cell->innerHTML);
                $removed = [...$removed, ...$this->cleaning->removed($html, true, new Message('{block}, row {row}, column {column}', ['block' => $block, 'row' => $number + 1, 'column' => $index + 1]))];
                $cells[] = $html === '' ? [] : ['html' => $html];
            }
            if (!$merged && count($cells) !== $count) {
                $problems[] = new DocumentProblem($line, new Message('Row {row} has {cells, plural, one {# cell} other {# cells}}, but the table has {count, plural, one {# column} other {# columns}}. Give every row one cell for each column; an empty one is <td></td>.', ['row' => $number + 1, 'cells' => count($cells), 'count' => $count]), $block);
            }
            $data['rows'][] = ['cells' => $cells];
        }

        return [$data, $problems, $removed];
    }

    /**
     * @return list<DocumentProblem>
     */
    private static function merged(Element $cell, int $row, int $column, int $line, Message $block): array
    {
        foreach (['colspan', 'rowspan'] as $span) {
            if ((int) ($cell->getAttribute($span) ?? '1') > 1) {
                return [new DocumentProblem($line, $row === 0
                    ? new Message('Column {column} of the heading row is merged with other cells ({span}). Split it into one cell for each column.', ['column' => $column + 1, 'span' => $span])
                    : new Message('Row {row}, column {column} is merged with other cells ({span}). Split it into one cell for each column and row.', ['row' => $row, 'column' => $column + 1, 'span' => $span]), $block)];
            }
        }

        return [];
    }

    private static function align(Element $cell, bool $rtl): ?string
    {
        $align = strtolower(trim($cell->getAttribute('align') ?? ''));
        if ($align === '' && preg_match('/text-align\s*:\s*([a-z]+)/i', (string) $cell->getAttribute('style'), $style) === 1) {
            $align = strtolower($style[1]);
        }

        return match ($align) {
            'center', 'centre' => 'center',
            'end' => 'end',
            'right' => $rtl ? null : 'end',
            'left' => $rtl ? 'end' : null,
            default => null,
        };
    }

    private static function text(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5);
    }
}
