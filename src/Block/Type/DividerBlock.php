<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * A line between two parts of the page (`<hr>`).
 */
final class DividerBlock implements StyledBlockType
{
    public function name(): string
    {
        return 'divider';
    }

    public function label(): string
    {
        return 'Divider';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => []];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([], [BlockOption::Width, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        return '<hr class="block-divider">';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        return '---';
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
