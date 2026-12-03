<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Core\Block\ShapedBlockType;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Module\Block\BlockContext;

/**
 * A block type that stores a table ({@see TableShape}), to test the shape checks and inline rich text before the
 * table block itself exists.
 */
final class GridBlockType implements ShapedBlockType
{
    public function name(): string
    {
        return 'acme.grid';
    }

    public function label(): string
    {
        return 'Grid';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return TableShape::schema();
    }

    public function shapeProblems(array $data): array
    {
        return TableShape::problems($data);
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
