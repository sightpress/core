<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\ControlKind;

/**
 * Where a block holds other blocks, as the documents name it (ADR-0095): `blocks` for a list of blocks in the block's
 * own data, `columns.2` for the blocks of the second item of a list (a column), or `columns.2.blocks` when its items
 * have more than one list of blocks. Also decides which block types can be written out as fields at all: a type whose
 * schema has something else (a list in a list, a group of fields) is locked in the documents.
 */
final class BlockPlaces
{
    /** Kinds of fields that are one value, written as `name: value`. */
    private const array SCALARS = [
        ControlKind::Text, ControlKind::Email, ControlKind::Textarea, ControlKind::Html, ControlKind::Code,
        ControlKind::Number, ControlKind::Select, ControlKind::Checkbox, ControlKind::Media,
    ];

    /**
     * Whether blocks with this schema can be written as fields (or, for a table, as a table).
     *
     * @param array<string, mixed> $schema
     */
    public static function writable(array $schema): bool
    {
        if (TableShape::is($schema)) {
            return true;
        }
        if (($schema['type'] ?? null) !== 'object' || !is_array($schema['properties'] ?? null)) {
            return false;
        }
        foreach (BlockData::properties($schema) as $property) {
            $kind = ControlKind::of($property);
            if ($kind === ControlKind::Items) {
                if (!array_all(BlockData::properties(self::items($property)), static fn (array $field): bool => self::isScalar($field) || ControlKind::of($field) === ControlKind::Blocks)) {
                    return false;
                }
            } elseif ($kind !== ControlKind::Blocks && !self::isScalar($property)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a field is one value that can be written on one line (after escaping).
     *
     * @param array<string, mixed> $property
     */
    public static function isScalar(array $property): bool
    {
        return in_array(ControlKind::of($property), self::SCALARS, true) && (isset($property['enum']) || in_array($property['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true));
    }

    /**
     * The item schema of a list field.
     *
     * @param array<string, mixed> $property
     *
     * @return array<string, mixed>
     */
    public static function items(array $property): array
    {
        /** @var array<string, mixed> $items */
        $items = is_array($property['items'] ?? null) ? $property['items'] : [];

        return $items;
    }

    /**
     * The block's own data and the blocks in each of its places, taken apart.
     *
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     *
     * @return array{array<array-key, mixed>, array<string, list<mixed>>}
     */
    public static function split(array $schema, array $data): array
    {
        $places = [];
        foreach (BlockData::properties($schema) as $name => $property) {
            $kind = ControlKind::of($property);
            if ($kind === ControlKind::Blocks && is_array($data[$name] ?? null)) {
                $places[$name] = array_values($data[$name]);
                unset($data[$name]);
            } elseif ($kind === ControlKind::Items && is_array($data[$name] ?? null)) {
                $lists = self::blockLists(self::items($property));
                if ($lists === []) {
                    continue;
                }
                $items = [];
                foreach (array_values($data[$name]) as $index => $item) {
                    $item = is_array($item) ? $item : [];
                    foreach ($lists as $list) {
                        $places[self::key($name, $index + 1, $list, count($lists))] = is_array($item[$list] ?? null) ? array_values($item[$list]) : [];
                        unset($item[$list]);
                    }
                    $items[] = $item;
                }
                $data[$name] = $items;
            }
        }

        return [$data, $places];
    }

    /**
     * Puts the blocks of each place back into the block's own data. Items that a place names but the own data
     * doesn't have yet are added; places of the schema that weren't written get no blocks.
     *
     * @param array<string, mixed>       $schema
     * @param array<array-key, mixed>    $data   the own data
     * @param array<string, list<mixed>> $places place => blocks
     *
     * @return array<array-key, mixed>
     */
    public static function join(array $schema, array $data, array $places): array
    {
        foreach ($places as $key => $blocks) {
            $place = self::parse($schema, $key);
            if ($place === null) {
                continue;
            }
            [$field, $index, $list] = $place;
            if ($index === null) {
                $data[$field] = $blocks;
                continue;
            }
            $items = is_array($data[$field] ?? null) ? array_values($data[$field]) : [];
            for ($i = count($items); $i < $index; ++$i) {
                $items[] = [];
            }
            $item = is_array($items[$index - 1]) ? $items[$index - 1] : [];
            $item[(string) $list] = $blocks;
            $items[$index - 1] = $item;
            $data[$field] = $items;
        }
        foreach (BlockData::properties($schema) as $name => $property) {
            if (ControlKind::of($property) !== ControlKind::Items || !is_array($data[$name] ?? null)) {
                continue;
            }
            $lists = self::blockLists(self::items($property));
            foreach ($data[$name] as $index => $item) {
                foreach ($lists as $list) {
                    if (is_array($item) && !isset($item[$list])) {
                        $item[$list] = [];
                    }
                }
                $data[$name][$index] = $item;
            }
        }

        return $data;
    }

    /**
     * What a place key means for the schema: `[field, item number or null, list in the item or null]`, or null
     * when the schema has no such place.
     *
     * @param array<string, mixed> $schema
     *
     * @return array{string, ?int, ?string}|null
     */
    public static function parse(array $schema, string $key): ?array
    {
        if (preg_match('/^([a-z][a-z0-9_]*)(?:\.([1-9]\d{0,2})(?:\.([a-z][a-z0-9_]*))?)?$/', $key, $match) !== 1) {
            return null;
        }
        $property = BlockData::properties($schema)[$match[1]] ?? null;
        $kind = $property === null ? null : ControlKind::of($property);
        $index = $match[2] ?? '';
        if ($kind === ControlKind::Blocks && $index === '') {
            return [$match[1], null, null];
        }
        if ($kind !== ControlKind::Items || $index === '' || $property === null) {
            return null;
        }
        $lists = self::blockLists(self::items($property));
        $list = $match[3] ?? '';
        if ($list === '' && count($lists) === 1) {
            return [$match[1], (int) $index, $lists[0]];
        }

        return in_array($list, $lists, true) ? [$match[1], (int) $index, $list] : null;
    }

    /**
     * Whether blocks of the schema hold other blocks (the columns).
     *
     * @param array<string, mixed> $schema
     */
    public static function holdsBlocks(array $schema): bool
    {
        foreach (BlockData::properties($schema) as $property) {
            $kind = ControlKind::of($property);
            if ($kind === ControlKind::Blocks || ($kind === ControlKind::Items && self::blockLists(self::items($property)) !== [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields of an item schema that are lists of blocks.
     *
     * @param array<string, mixed> $items
     *
     * @return list<string>
     */
    public static function blockLists(array $items): array
    {
        return array_keys(array_filter(BlockData::properties($items), static fn (array $field): bool => ControlKind::of($field) === ControlKind::Blocks));
    }

    private static function key(string $field, int $index, string $list, int $lists): string
    {
        return $lists === 1 ? sprintf('%s.%d', $field, $index) : sprintf('%s.%d.%s', $field, $index, $list);
    }
}
