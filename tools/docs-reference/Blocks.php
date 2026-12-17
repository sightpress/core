<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use SightPress\Core\Block\Contract\BlockStyleChoices;
use SightPress\Core\Block\Contract\BlockStyleLabels;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Module\Block\BlockOption;

/**
 * Every block type of a new site, from the block type catalogue: its fields (from its JSON Schema) and the looks an
 * editor can choose; and every value of the shared looks.
 */
final readonly class Blocks
{
    public function __construct(private Workspace $workspace)
    {
    }

    public function types(): string
    {
        $catalogue = Services::get($this->workspace->site(), BlockTypeCatalogue::class);
        $rows = [];
        foreach ($catalogue->all() as $name => $type) {
            $styles = $catalogue->stylesOf($name);
            $looks = [];
            foreach ($styles === null ? [] : BlockStyleChoices::choices($styles) as $key => $values) {
                $looks[] = Html::text((string) BlockStyleLabels::choice($key)) . ' (' . Html::code($key) . '): '
                    . implode(', ', array_map(Html::code(...), $values));
            }
            $rows[] = [
                Html::code($name),
                Html::text($type->label()),
                Html::items($this->fields($type->schema())),
                Html::items($looks),
                Html::code($catalogue->moduleOf($name) ?? 'unknown') . ', version ' . $type->version(),
            ];
        }

        return Html::table(
            'Block types, their fields and the looks an editor can choose',
            ['Block type', 'Name in the editor', 'Fields', 'Looks (default first)', 'Module and version'],
            $rows,
            ['', '', 'None', 'None', ''],
        );
    }

    public function looks(): string
    {
        $rows = [];
        foreach (BlockOption::cases() as $option) {
            $values = [];
            foreach ($option->values() as $value) {
                $values[] = Html::code($value) . ': ' . Html::text((string) BlockStyleLabels::value($value));
            }
            $hint = BlockStyleLabels::hint($option->value);
            $rows[] = [
                Html::code($option->value),
                Html::text((string) BlockStyleLabels::choice($option->value)),
                Html::items($values),
                $hint === null ? '' : Html::text((string) $hint),
            ];
        }

        return Html::table(
            'Looks shared by block types, and their values (the default first)',
            ['Look', 'Name in the editor', 'Values', 'Hint in the editor'],
            $rows,
            ['', '', '', 'None'],
        );
    }

    /**
     * @param array<mixed> $schema
     *
     * @return list<string> HTML, one item per field
     */
    private function fields(array $schema): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $items = [];
        foreach ($properties as $name => $property) {
            if (!is_array($property)) {
                continue;
            }
            $notes = in_array($name, $required, true) ? ['required'] : [];
            $notes = [...$notes, ...self::kind($property)];
            $title = is_string($property['title'] ?? null) ? $property['title'] : '';
            $item = Html::code((string) $name) . ' (' . implode('; ', $notes) . ')' . ($title === '' ? '' : ': ' . Html::text($title));
            $nested = is_array($property['items'] ?? null) ? $property['items'] : null;
            if ($nested !== null && is_array($nested['properties'] ?? null)) {
                $item .= ', each with:' . Html::list($this->fields($nested));
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<mixed> $property
     *
     * @return list<string> HTML
     */
    private static function kind(array $property): array
    {
        $type = $property['type'] ?? null;
        $notes = [];
        if (is_array($property['enum'] ?? null)) {
            $notes[] = 'one of ' . implode(', ', array_map(static fn (mixed $value): string => Html::code(is_scalar($value) ? (string) $value : ''), $property['enum']));
        } elseif ($type === 'string') {
            $notes[] = is_int($property['maxLength'] ?? null) ? sprintf('text, up to %d characters', $property['maxLength']) : 'text';
        } elseif ($type === 'integer') {
            $notes[] = match ($property['format'] ?? null) {
                null => self::range('a whole number', $property),
                default => 'a file of the media library',
            };
        } elseif ($type === 'boolean') {
            $notes[] = 'yes or no';
        } elseif ($type === 'array') {
            $min = is_int($property['minItems'] ?? null) ? $property['minItems'] : null;
            $max = is_int($property['maxItems'] ?? null) ? $property['maxItems'] : null;
            $notes[] = match (true) {
                $min !== null && $max !== null => sprintf('a list of %d to %d', $min, $max),
                $max !== null => sprintf('a list of up to %d', $max),
                $min !== null => sprintf('a list of at least %d', $min),
                default => 'a list',
            };
        } elseif ($type === 'object') {
            $notes[] = 'a group of fields';
        } else {
            $notes[] = 'any value';
        }

        return $notes;
    }

    /**
     * @param array<mixed> $property
     */
    private static function range(string $what, array $property): string
    {
        $min = is_int($property['minimum'] ?? null) ? $property['minimum'] : null;
        $max = is_int($property['maximum'] ?? null) ? $property['maximum'] : null;

        return match (true) {
            $min !== null && $max !== null => sprintf('%s from %d to %d', $what, $min, $max),
            $min !== null => sprintf('%s from %d', $what, $min),
            $max !== null => sprintf('%s up to %d', $what, $max),
            default => $what,
        };
    }
}
