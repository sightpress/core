<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Markdown;

use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Template\Message;

/**
 * A table as a Markdown pipe table (ADR-0095): a heading row, a separator row that gives each column's alignment
 * (`---`, `:---:`, `---:`) and one line per row, one space on each side of a cell and no padding. Rows are read from
 * the source by this class, not by the parser, because `league/commonmark`'s table extension pads short rows, drops
 * extra cells, takes a line without bars after a table as another row and leaves a table whose separator doesn't match
 * its headings as a paragraph: here each of those is an error with its line. `\|` is a bar inside a cell; a line break
 * in a cell is `<br>`.
 */
final readonly class MarkdownTable
{
    private const string SEPARATOR = '/^\s*\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/';

    public function __construct(private MarkdownText $text)
    {
    }

    /**
     * @param array<array-key, mixed> $data the table block's data
     *
     * @return list<string>
     */
    public function write(array $data): array
    {
        $columns = is_array($data['columns'] ?? null) ? array_values($data['columns']) : [];
        if ($columns === []) {
            return [];
        }
        $headings = [];
        $separators = [];
        foreach ($columns as $column) {
            $column = is_array($column) ? $column : [];
            $headings[] = MarkdownText::plain(is_string($column['heading'] ?? null) ? $column['heading'] : '', true);
            $separators[] = match ($column['align'] ?? null) {
                'center' => ':---:',
                'end' => '---:',
                default => '---',
            };
        }
        $lines = [self::line($headings), self::line($separators)];
        /** @var array<string, mixed> $grid */
        $grid = $data;
        foreach (TableShape::grid($grid) as $cells) {
            $lines[] = self::line(array_map(fn (?string $html): string => $html === null ? '' : $this->text->writeInline($html), $cells));
        }

        return $lines;
    }

    /**
     * Whether the line is a table's heading row followed by its separator row.
     */
    public static function starts(string $line, ?string $next): bool
    {
        return $next !== null && self::hasBar($line) && preg_match(self::SEPARATOR, $next) === 1;
    }

    /**
     * Whether a line has a bar that isn't escaped.
     */
    public static function hasBar(string $line): bool
    {
        return count(self::split($line)) > 1 || preg_match('/^\s*\|/', $line) === 1;
    }

    /**
     * Reads a table: its heading row, separator row and rows, each with its line number.
     *
     * @param list<array{string, int}> $lines
     *
     * @return array{array{columns: list<array<string, string>>, rows: list<array{cells: list<array<string, string>>}>}, list<DocumentProblem>, list<Message>}
     */
    public function read(array $lines, Message $block): array
    {
        [[$header, $headerLine], [$separator, $separatorLine]] = $lines;
        $headings = self::split($header);
        $aligns = self::split($separator);
        $problems = [];
        $removed = [];
        if (count($aligns) !== count($headings)) {
            $problems[] = new DocumentProblem($separatorLine, new Message('The separator row has {aligns, plural, one {# column} other {# columns}}, but the heading row above it has {count}. Give each column one --- (or :---: or ---:).', ['aligns' => count($aligns), 'count' => count($headings)]), $block);
        }
        $columns = [];
        foreach ($headings as $index => $heading) {
            [$text, $took] = $this->text->readPlain($heading, $headerLine, $block);
            $removed = [...$removed, ...$took];
            $align = preg_match('/^(:?)-+(:?)$/', $aligns[$index] ?? '', $match) === 1 ? match (true) {
                $match[1] !== '' && $match[2] !== '' => 'center',
                $match[2] !== '' => 'end',
                default => null,
            } : null;
            $columns[] = ($text === '' ? [] : ['heading' => $text]) + ($align === null ? [] : ['align' => $align]);
        }
        $rows = [];
        foreach (array_slice($lines, 2) as [$line, $number]) {
            $cells = self::split($line);
            if (count($cells) !== count($headings)) {
                $problems[] = new DocumentProblem($number, new Message('This row has {cells, plural, one {# cell} other {# cells}}, but the table has {count, plural, one {# column} other {# columns}}. Write one cell for each column, an empty one as | |.', ['cells' => count($cells), 'count' => count($headings)]), $block);
                continue;
            }
            $row = [];
            foreach ($cells as $cell) {
                [$html, $took] = $cell === '' ? ['', []] : $this->text->readInline($cell, $number, $block);
                $removed = [...$removed, ...$took];
                $row[] = $html === '' ? [] : ['html' => $html];
            }
            $rows[] = ['cells' => $row];
        }

        return [['columns' => $columns, 'rows' => $rows], $problems, $removed];
    }

    /**
     * The lines of a table that starts at `$from`, and the problem with what follows it: a line without bars right
     * after a table is an error, not another row.
     *
     * @param list<array{string, int}> $lines
     *
     * @return array{list<array{string, int}>, ?DocumentProblem}
     */
    public static function take(array $lines, int $from, Message $block): array
    {
        $table = [$lines[$from], $lines[$from + 1]];
        for ($at = $from + 2; $at < count($lines) && trim($lines[$at][0]) !== ''; ++$at) {
            if (!self::hasBar($lines[$at][0])) {
                return [$table, new DocumentProblem($lines[$at][1], new Message('This line comes right after a table but has no vertical bars. Leave an empty line after the table, or write the row with its bars.'), $block)];
            }
            $table[] = $lines[$at];
        }

        return [$table, null];
    }

    /**
     * The cells of a row: split at bars that aren't escaped, the outer bars left out, each cell trimmed; `\|` becomes
     * a bar in the cell.
     *
     * @return list<string>
     */
    public static function split(string $line): array
    {
        $line = trim($line);
        $cells = [];
        $cell = '';
        $length = strlen($line);
        for ($at = 0; $at < $length; ++$at) {
            $char = $line[$at];
            if ($char === '\\' && $at + 1 < $length) {
                $next = $line[++$at];
                $cell .= $next === '|' ? '|' : '\\' . $next;
            } elseif ($char === '|') {
                $cells[] = $cell;
                $cell = '';
            } else {
                $cell .= $char;
            }
        }
        $cells[] = $cell;
        if (str_starts_with($line, '|')) {
            array_shift($cells);
        }
        if (count($cells) > 1 && preg_match('/(?<!\\\\)(?:\\\\\\\\)*\|$/', $line) === 1) {
            array_pop($cells);
        }

        return array_map(trim(...), $cells);
    }

    /**
     * @param list<string> $cells
     */
    private static function line(array $cells): string
    {
        return '| ' . implode(' | ', $cells) . ' |';
    }
}
