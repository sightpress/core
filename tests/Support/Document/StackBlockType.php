<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Document;

use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockType;

/**
 * A module's block type that holds a list of blocks directly in its data (not in items, as the columns do), for the
 * page editors' tests.
 */
final class StackBlockType implements BlockType
{
    public function name(): string
    {
        return 'acme.stack';
    }

    public function label(): string
    {
        return 'Stack';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['title' => 'Title', 'type' => 'string'],
                'blocks' => ['title' => 'Blocks', 'type' => 'array', 'items' => ['type' => 'object']],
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
