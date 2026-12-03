<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

/**
 * The changes an editor makes to a table's rows and columns ({@see TableShape}), on its stored data. A column change
 * reaches the heading and every row together, so no cell ever moves to another column; rows that were short get
 * their empty cells first. Indexes start at 0; one that isn't there leaves the table as it is.
 */
final class TableEdit
{
    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function addRow(array $data): array
    {
        $data = self::even($data);
        $rows = self::rows($data);
        $rows[] = ['cells' => array_fill(0, count(self::columns($data)), [])];
        $data['rows'] = $rows;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function moveRow(array $data, int $from, int $to): array
    {
        $data['rows'] = self::move(self::rows($data), $from, $to);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function removeRow(array $data, int $index): array
    {
        $data['rows'] = self::remove(self::rows($data), $index);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function addColumn(array $data): array
    {
        $data = self::even($data);
        $data['columns'] = [...self::columns($data), []];
        $data['rows'] = array_map(static fn (array $row): array => ['cells' => [...self::cells($row), []]] + $row, self::rows($data));

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function moveColumn(array $data, int $from, int $to): array
    {
        $data = self::even($data);
        $data['columns'] = self::move(self::columns($data), $from, $to);
        $data['rows'] = array_map(static fn (array $row): array => ['cells' => self::move(self::cells($row), $from, $to)] + $row, self::rows($data));

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function removeColumn(array $data, int $index): array
    {
        $data = self::even($data);
        $data['columns'] = self::remove(self::columns($data), $index);
        $data['rows'] = array_map(static fn (array $row): array => ['cells' => self::remove(self::cells($row), $index)] + $row, self::rows($data));

        return $data;
    }

    /**
     * The words in a row, cell by cell, for asking before it is removed; empty when it has none.
     *
     * @param array<string, mixed> $data
     */
    public static function rowText(array $data, int $index): string
    {
        $row = self::rows($data)[$index] ?? [];

        return self::words(array_map(static fn (array $cell): mixed => $cell['html'] ?? null, self::cells($row)));
    }

    /**
     * The words in a column, its heading first.
     *
     * @param array<string, mixed> $data
     */
    public static function columnText(array $data, int $index): string
    {
        $words = [self::columns($data)[$index]['heading'] ?? null];
        foreach (self::rows($data) as $row) {
            $words[] = self::cells($row)[$index]['html'] ?? null;
        }

        return self::words($words);
    }

    /**
     * Every row with exactly one cell per column: short rows get empty cells, long ones lose the extra ones (which
     * the table never shows).
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function even(array $data): array
    {
        $count = count(self::columns($data));
        $data['rows'] = array_map(static fn (array $row): array => ['cells' => array_slice(array_pad(self::cells($row), $count, []), 0, $count)] + $row, self::rows($data));

        return $data;
    }

    /**
     * @param list<mixed> $values
     */
    private static function words(array $values): string
    {
        $words = [];
        foreach ($values as $value) {
            $text = is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_ireplace('<br>', ' ', $value)), ENT_QUOTES | ENT_HTML5))) : '';
            if ($text !== '') {
                $words[] = $text;
            }
        }

        return implode(', ', $words);
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    private static function move(array $items, int $from, int $to): array
    {
        if (!array_key_exists($from, $items) || !array_key_exists($to, $items)) {
            return $items;
        }
        $item = array_splice($items, $from, 1);
        array_splice($items, $to, 0, $item);

        return $items;
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    private static function remove(array $items, int $index): array
    {
        if (array_key_exists($index, $items)) {
            array_splice($items, $index, 1);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function columns(array $data): array
    {
        return self::objects($data['columns'] ?? null);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(array $data): array
    {
        return self::objects($data['rows'] ?? null);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<array<string, mixed>>
     */
    private static function cells(array $row): array
    {
        return self::objects($row['cells'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function objects(mixed $list): array
    {
        /** @var list<array<string, mixed>> */
        return is_array($list) ? array_values(array_map(static fn (mixed $item): array => is_array($item) ? $item : [], $list)) : [];
    }
}
