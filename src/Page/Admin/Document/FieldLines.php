<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\ControlKind;
use SightPress\Core\Template\Message;

/**
 * A block's own data as `name: value` fields, following its schema, for every codec (ADR-0095). A field of the block
 * is its name (`alt`); a field of the second item of a list is `images.2.alt`; an item with nothing in it is the line
 * `images.2` with no value, so it keeps its place. Values are text: a box that is ticked is `yes`, one that isn't is
 * `no`, a number or media file is its number, and the rest is the text itself (codecs escape line breaks).
 *
 * Reading checks the names against the schema and turns the values back into numbers and yes/no, like the block
 * view does; whether the values are allowed is left to the block checks when the page is saved.
 */
final class FieldLines
{
    /** No list in a block has more items than this. */
    public const int MAX_ITEMS = 999;

    /**
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data the own data ({@see BlockPlaces::split()})
     *
     * @return list<FieldLine>
     */
    public static function write(array $schema, array $data): array
    {
        $lines = [];
        foreach (BlockData::properties($schema) as $name => $property) {
            if (!array_key_exists($name, $data)) {
                continue;
            }
            if (ControlKind::of($property) !== ControlKind::Items) {
                $lines[] = new FieldLine($name, self::text($data[$name]));
                continue;
            }
            $items = BlockPlaces::items($property);
            $hasPlaces = BlockPlaces::blockLists($items) !== [];
            foreach (is_array($data[$name]) ? array_values($data[$name]) : [] as $index => $item) {
                $written = 0;
                foreach (BlockData::properties($items) as $field => $itemProperty) {
                    if (is_array($item) && array_key_exists($field, $item) && BlockPlaces::isScalar($itemProperty)) {
                        $lines[] = new FieldLine(sprintf('%s.%d.%s', $name, $index + 1, $field), self::text($item[$field]));
                        ++$written;
                    }
                }
                if ($written === 0 && !$hasPlaces) {
                    $lines[] = new FieldLine(sprintf('%s.%d', $name, $index + 1), '');
                }
            }
        }

        return $lines;
    }

    /**
     * Whether the own data can be written as fields without losing anything: every key is in the schema and every
     * value is one the fields can hold. Data that doesn't fit is kept by locking the block.
     *
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     */
    public static function fits(array $schema, array $data): bool
    {
        $properties = BlockData::properties($schema);
        foreach ($data as $name => $value) {
            $property = $properties[$name] ?? null;
            if ($property === null) {
                return false;
            }
            if (ControlKind::of($property) !== ControlKind::Items) {
                if (!is_scalar($value)) {
                    return false;
                }
                continue;
            }
            if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_ITEMS) {
                return false;
            }
            $items = BlockPlaces::items($property);
            foreach ($value as $item) {
                if (!is_array($item) || !self::fits($items, $item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<FieldLine>      $lines
     * @param Message              $block what the block is called in problems
     *
     * @return array{array<string, mixed>, list<DocumentProblem>}
     */
    public static function read(array $schema, array $lines, Message $block): array
    {
        $properties = BlockData::properties($schema);
        $data = [];
        $problems = [];
        $seen = [];
        foreach ($lines as $line) {
            if (isset($seen[$line->name])) {
                $problems[] = new DocumentProblem($line->line, new Message('The field “{field}” is written twice.', ['field' => $line->name]), $block);
                continue;
            }
            $seen[$line->name] = true;
            $parts = explode('.', $line->name);
            $property = $properties[$parts[0]] ?? null;
            $kind = $property === null ? null : ControlKind::of($property);
            if ($property !== null && count($parts) === 1 && BlockPlaces::isScalar($property)) {
                $value = self::value($property, $line->value);
                if ($value instanceof Message) {
                    $problems[] = new DocumentProblem($line->line, $value, $block);
                } elseif ($value !== null) {
                    $data[$parts[0]] = $value;
                }
                continue;
            }
            $index = isset($parts[1]) && preg_match('/^[1-9]\d{0,2}$/', $parts[1]) === 1 ? (int) $parts[1] : null;
            if ($property === null || $kind !== ControlKind::Items || $index === null || count($parts) > 3) {
                $problems[] = new DocumentProblem($line->line, new Message('This block has no field called “{field}”.', ['field' => $line->name]), $block);
                continue;
            }
            $items = BlockPlaces::items($property);
            /** @var list<array<string, mixed>> $list */
            $list = is_array($data[$parts[0]] ?? null) ? $data[$parts[0]] : [];
            for ($i = count($list); $i < $index; ++$i) {
                $list[] = [];
            }
            $data[$parts[0]] = $list;
            if (count($parts) === 2) {
                if (trim($line->value) !== '') {
                    $problems[] = new DocumentProblem($line->line, new Message('“{field}” only marks an empty item and can’t have a value. Write its fields as “{field}.name: value”.', ['field' => $line->name]), $block);
                }
                continue;
            }
            $field = BlockData::properties($items)[$parts[2]] ?? null;
            if ($field === null || !BlockPlaces::isScalar($field)) {
                $problems[] = new DocumentProblem($line->line, new Message('This block has no field called “{field}”.', ['field' => $line->name]), $block);
                continue;
            }
            $value = self::value($field, $line->value);
            if ($value instanceof Message) {
                $problems[] = new DocumentProblem($line->line, $value, $block);
            } elseif ($value !== null) {
                $list[$index - 1][$parts[2]] = $value;
                $data[$parts[0]] = $list;
            }
        }

        return [self::ordered($properties, $data), $problems];
    }

    /**
     * A value as it is written.
     */
    public static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            is_int($value), is_float($value), is_string($value) => (string) $value,
            default => '',
        };
    }

    /**
     * A written value as the block stores it, null for an empty one, or why it can't be read.
     *
     * @param array<string, mixed> $property
     */
    private static function value(array $property, string $text): mixed
    {
        $kind = ControlKind::of($property);
        if ($kind === ControlKind::Checkbox) {
            return match (mb_strtolower(trim($text))) {
                'yes' => true,
                'no' => false,
                '' => null,
                default => new Message('Write yes or no here, not “{value}”.', ['value' => mb_substr(trim($text), 0, 40)]),
            };
        }
        if (trim($text) === '') {
            return null;
        }
        if ($kind === ControlKind::Select) {
            foreach (ControlKind::choices($property) as $choice) {
                if ((string) $choice === trim($text)) {
                    return $choice;
                }
            }

            return trim($text);
        }
        if (($property['type'] ?? null) === 'integer') {
            return preg_match('/^\s*-?\d{1,15}\s*$/', $text) === 1 ? (int) $text : trim($text);
        }
        if ($kind === ControlKind::Number) {
            return is_numeric(trim($text)) ? (float) $text : trim($text);
        }

        return str_replace("\r\n", "\n", $text);
    }

    /**
     * The fields in the schema's order, so the same fields written in another order read the same.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param array<string, mixed>                $data
     *
     * @return array<string, mixed>
     */
    private static function ordered(array $properties, array $data): array
    {
        $ordered = [];
        foreach ($properties as $name => $property) {
            if (!array_key_exists($name, $data)) {
                continue;
            }
            $value = $data[$name];
            if (ControlKind::of($property) === ControlKind::Items && is_array($value)) {
                $items = BlockData::properties(BlockPlaces::items($property));
                $list = [];
                foreach ($value as $item) {
                    /** @var array<string, mixed> $item */
                    $list[] = self::ordered($items, $item);
                }
                $value = $list;
            }
            $ordered[$name] = $value;
        }

        return $ordered;
    }
}
