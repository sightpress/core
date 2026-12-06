<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Document;

use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockType;

/**
 * A module's block type for the page editors' tests: text, a choice, a box to tick, a whole number, a decimal number
 * and a list of links, all of which can be written as fields.
 */
final class NoteBlockType implements BlockType
{
    public function name(): string
    {
        return 'acme.note';
    }

    public function label(): string
    {
        return 'Note';
    }

    public function version(): int
    {
        return 2;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['text'],
            'properties' => [
                'text' => ['title' => 'Text', 'type' => 'string', 'maxLength' => 2000],
                'tone' => ['title' => 'Tone', 'enum' => ['calm', 'loud', 7]],
                'pinned' => ['title' => 'Pinned', 'type' => 'boolean'],
                'priority' => ['title' => 'Priority', 'type' => 'integer'],
                'ratio' => ['title' => 'Ratio', 'type' => 'number'],
                'links' => ['title' => 'Links', 'type' => 'array', 'items' => ['title' => 'Link', 'type' => 'object', 'properties' => [
                    'text' => ['title' => 'Link text', 'type' => 'string'],
                    'url' => ['title' => 'Address', 'type' => 'string', 'format' => 'link'],
                ]]],
            ],
        ];
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        return '';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        return '';
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [];
    }
}
