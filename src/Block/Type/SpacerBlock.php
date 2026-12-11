<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockType;

/**
 * Empty space, in one of the theme's sizes. It is only decoration, so nothing of it is read out or printed as Markdown.
 */
final class SpacerBlock implements BlockType
{
    public const array SIZES = ['small', 'medium', 'large'];

    public function name(): string
    {
        return 'spacer';
    }

    public function label(): string
    {
        return 'Space';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['size'],
            'properties' => [
                'size' => ['title' => 'Size', 'enum' => self::SIZES, 'enumLabels' => ['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large']],
            ],
        ];
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $size = Html::choice($data['size'] ?? null, self::SIZES, 'medium');

        return '<div class="block-spacer block-spacer--' . $size . '" aria-hidden="true"></div>';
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
