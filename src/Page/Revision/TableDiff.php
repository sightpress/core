<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Revision;

use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Template\Message;

/**
 * Compares the columns and rows of two versions of a table. Fields compared by position would show every row after
 * a new first row as changed, so columns are paired first (by heading), then rows: by their cells in those columns,
 * then by their first cell, then by place. Rows in both are compared cell by cell, a changed cell named by its row
 * and column ("Row 3, Opens"); a row out of order with the others also says where it was. The others are added or
 * removed. Columns are said the same way. The rows come in the order of the newer version, removed ones where they
 * were.
 */
final class TableDiff
{
    private const array ALIGNS = ['center' => 'Centre', 'end' => 'At the end of the line'];

    /**
     * @param array<array-key, mixed> $old the older table's data, `[]` when it is new
     * @param array<array-key, mixed> $new the newer table's data, `[]` when it was removed
     *
     * @return list<DiffRow>
     */
    public static function compare(array $old, array $new): array
    {
        $oldColumns = self::columns($old);
        $newColumns = self::columns($new);
        $columns = self::pair(array_column($oldColumns, 'heading'), array_column($newColumns, 'heading'));
        $diff = [];
        foreach ($columns as [$i, $j, $moved]) {
            $diff = [...$diff, ...self::column($i === null ? null : $oldColumns[$i], $j === null ? null : $newColumns[$j], $i, $j, $moved)];
        }

        /** @var array<string, mixed> $old */
        $oldGrid = TableShape::grid($old);
        /** @var array<string, mixed> $new */
        $newGrid = TableShape::grid($new);
        $both = array_values(array_filter($columns, static fn (array $pair): bool => $pair[0] !== null && $pair[1] !== null));
        $key = static fn (array $cells, int $side): string => (string) json_encode(array_map(static fn (array $pair): string => self::text($cells[(int) $pair[$side]] ?? null), $both));
        $name = static fn (array $cells): string => self::text($cells[0] ?? null);
        $rows = self::pair(array_map(static fn (array $cells): string => $key($cells, 0), $oldGrid), array_map(static fn (array $cells): string => $key($cells, 1), $newGrid), array_map($name, $oldGrid), array_map($name, $newGrid));
        foreach ($rows as [$i, $j, $moved]) {
            if ($j === null) {
                $diff[] = new DiffRow([new Message('Row {index} before', ['index' => (int) $i + 1])], TextDiff::REMOVED, [[TextDiff::REMOVED, self::row($oldGrid[(int) $i])]]);
            } elseif ($i === null) {
                $diff[] = new DiffRow([new Message('Row {index}', ['index' => $j + 1])], TextDiff::ADDED, [[TextDiff::ADDED, self::row($newGrid[$j])]]);
            } else {
                if ($moved) {
                    $diff[] = new DiffRow([new Message('Row {index}', ['index' => $j + 1])], DiffRow::MOVED, [[TextDiff::SAME, new Message('Moved here from row {from}.', ['from' => $i + 1])]]);
                }
                $diff = [...$diff, ...self::cells($oldGrid[$i], $newGrid[$j], $j, $columns, $oldColumns, $newColumns)];
            }
        }

        return $diff;
    }

    /**
     * @param array{heading: string, align: string}|null $old
     * @param array{heading: string, align: string}|null $new
     *
     * @return list<DiffRow>
     */
    private static function column(?array $old, ?array $new, ?int $i, ?int $j, bool $moved): array
    {
        if ($new === null || $j === null) {
            return [new DiffRow([new Message('Column {index} before', ['index' => (int) $i + 1])], TextDiff::REMOVED, [[TextDiff::REMOVED, self::heading($old['heading'] ?? '')]])];
        }
        $label = new Message('Column {index}', ['index' => $j + 1]);
        if ($old === null) {
            return [new DiffRow([$label], TextDiff::ADDED, [[TextDiff::ADDED, self::heading($new['heading'])]])];
        }
        $diff = $moved ? [new DiffRow([$label], DiffRow::MOVED, [[TextDiff::SAME, new Message('Moved here from column {from}.', ['from' => (int) $i + 1])]])] : [];
        if (!TextDiff::same($old['heading'], $new['heading'])) {
            $diff[] = new DiffRow([$label, new Message('Column heading')], DiffRow::CHANGED, TextDiff::compare($old['heading'], $new['heading']));
        }
        if ($old['align'] !== $new['align']) {
            $diff[] = new DiffRow([$label, new Message('Line up the text')], DiffRow::CHANGED, [[TextDiff::REMOVED, self::align($old['align'])], [TextDiff::ADDED, self::align($new['align'])]]);
        }

        return $diff;
    }

    /**
     * The cells of a row in both versions: changed ones compared word by word, and the cells of added or removed
     * columns that have text.
     *
     * @param list<string|null>                         $old
     * @param list<string|null>                         $new
     * @param list<array{?int, ?int, bool}>             $columns
     * @param list<array{heading: string, align: string}> $oldColumns
     * @param list<array{heading: string, align: string}> $newColumns
     *
     * @return list<DiffRow>
     */
    private static function cells(array $old, array $new, int $row, array $columns, array $oldColumns, array $newColumns): array
    {
        $diff = [];
        foreach ($columns as [$i, $j]) {
            $before = $i === null ? '' : self::text($old[$i]);
            $after = $j === null ? '' : self::text($new[$j]);
            if ($before === $after) {
                continue;
            }
            $heading = $j === null ? $oldColumns[(int) $i]['heading'] : $newColumns[$j]['heading'];
            $label = [new Message('Row {row}, {column}', ['row' => $row + 1, 'column' => $heading === '' ? new Message('column {index}', ['index' => ($j ?? (int) $i) + 1]) : $heading])];
            $diff[] = match (true) {
                $before === '' => new DiffRow($label, TextDiff::ADDED, [[TextDiff::ADDED, $after]]),
                $after === '' => new DiffRow($label, TextDiff::REMOVED, [[TextDiff::REMOVED, $before]]),
                default => new DiffRow($label, DiffRow::CHANGED, TextDiff::compare($before, $after)),
            };
        }

        return $diff;
    }

    /**
     * Pairs two lists: by equal keys in order first, then by equal keys elsewhere, then by name (a row's first cell),
     * then by place (between the pairs around it). A pair that is out of order with the others is moved.
     *
     * @param list<string>      $old   keys of the older list
     * @param list<string>      $new   keys of the newer list
     * @param list<string>|null $oldNames what each old one is called (a row's first cell), `''` for nothing
     * @param list<string>|null $newNames the same for the new ones
     *
     * @return list<array{?int, ?int, bool}> `[old, new, moved]` in the order of the new list, removed ones where they were
     */
    private static function pair(array $old, array $new, ?array $oldNames = null, ?array $newNames = null): array
    {
        /** @var array<int, int> $match new index => old index */
        $match = [];
        foreach (RevisionDiff::common($old, $new) as [$i, $j]) {
            if ($i !== null && $j !== null) {
                $match[$j] = $i;
            }
        }
        $find = static function (int $j, \Closure $fits) use (&$match, $old): void {
            foreach (array_keys($old) as $i) {
                if (!in_array($i, $match, true) && $fits($i) === true) {
                    $match[$j] = $i;

                    return;
                }
            }
        };
        foreach (array_keys($new) as $j) {
            if (!isset($match[$j])) {
                $find($j, static fn (int $i): bool => $old[$i] === $new[$j]);
            }
        }
        foreach (array_keys($new) as $j) {
            $name = $newNames[$j] ?? '';
            if (!isset($match[$j]) && $name !== '') {
                $find($j, static fn (int $i): bool => ($oldNames[$i] ?? null) === $name);
            }
        }
        foreach (array_keys($new) as $j) {
            if (!isset($match[$j])) {
                $before = -1;
                $after = count($old);
                foreach ($match as $l => $k) {
                    $before = $l < $j ? max($before, $k) : $before;
                    $after = $l > $j ? min($after, $k) : $after;
                }
                $find($j, static fn (int $i): bool => $i > $before && $i < $after);
            }
        }
        ksort($match);
        $kept = self::increasing($match);

        $pairs = [];
        $next = 0;
        $flush = static function (int $until) use (&$next, &$pairs, $match): void {
            for (; $next < $until; ++$next) {
                if (!in_array($next, $match, true)) {
                    $pairs[] = [$next, null, false];
                }
            }
        };
        foreach (array_keys($new) as $j) {
            if (!isset($match[$j])) {
                $pairs[] = [null, $j, false];
                continue;
            }
            if (isset($kept[$j])) {
                $flush($match[$j]);
            }
            $pairs[] = [$match[$j], $j, !isset($kept[$j])];
        }
        $flush(count($old));

        return $pairs;
    }

    /**
     * The pairs that stay in order: the longest run of them whose old places increase, keyed by new place.
     *
     * @param array<int, int> $match new index => old index, sorted by new index
     *
     * @return array<int, true>
     */
    private static function increasing(array $match): array
    {
        $js = array_keys($match);
        $length = [];
        $from = [];
        foreach ($js as $a => $j) {
            $length[$a] = 1;
            $from[$a] = null;
            for ($b = 0; $b < $a; ++$b) {
                if ($match[$js[$b]] < $match[$j] && $length[$b] + 1 > $length[$a]) {
                    $length[$a] = $length[$b] + 1;
                    $from[$a] = $b;
                }
            }
        }
        $kept = [];
        $at = $length === [] ? null : array_search(max($length), $length, true);
        while (is_int($at)) {
            $kept[$js[$at]] = true;
            $at = $from[$at];
        }

        return $kept;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<array{heading: string, align: string}>
     */
    private static function columns(array $data): array
    {
        $columns = [];
        foreach (is_array($data['columns'] ?? null) ? $data['columns'] : [] as $column) {
            $column = is_array($column) ? $column : [];
            $columns[] = [
                'heading' => is_string($column['heading'] ?? null) ? RevisionDiff::plain($column['heading']) : '',
                'align' => is_string($column['align'] ?? null) ? $column['align'] : 'start',
            ];
        }

        return $columns;
    }

    /**
     * @param list<string|null> $cells
     */
    private static function row(array $cells): string|Message
    {
        $text = implode(' | ', array_map(self::text(...), $cells));

        return trim(str_replace('|', '', $text)) === '' ? new Message('An empty row') : $text;
    }

    private static function text(mixed $html): string
    {
        return is_string($html) ? RevisionDiff::plain($html) : '';
    }

    private static function heading(string $heading): string|Message
    {
        return $heading === '' ? new Message('No heading') : $heading;
    }

    private static function align(string $align): Message
    {
        return new Message(self::ALIGNS[$align] ?? 'At the start');
    }
}
