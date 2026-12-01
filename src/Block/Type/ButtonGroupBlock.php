<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Rule\ButtonsRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * Two or three buttons in a row, as a list; they wrap when there isn't room. At most one is primary.
 */
final class ButtonGroupBlock implements StyledBlockType
{
    public function name(): string
    {
        return 'button_group';
    }

    public function label(): string
    {
        return 'Buttons in a row';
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
            'required' => ['buttons'],
            'properties' => [
                'buttons' => [
                    'title' => 'Buttons',
                    'type' => 'array',
                    'minItems' => 2,
                    'maxItems' => 3,
                    'items' => [
                        'title' => 'Button',
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text', 'url'],
                        'properties' => [
                            'text' => ['title' => 'Button text', 'description' => 'Say what happens, for example "Book a visit".', 'type' => 'string', 'minLength' => 1, 'maxLength' => 80, 'pattern' => '\\S'],
                            'url' => ['title' => 'Link address', 'description' => 'A page of this site, such as /contact, or a full address such as https://example.org.', 'type' => 'string', 'maxLength' => 2000, 'format' => SchemaConstraints::FORMAT_LINK],
                            'style' => ['title' => 'Style', 'description' => 'Only one button can be primary: the main thing to do.', 'enum' => ['primary', 'secondary'], 'enumLabels' => ['primary' => 'Primary', 'secondary' => 'Secondary']],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([], [BlockOption::Align, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        return ButtonList::html($data, 'block-button-group');
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        return ButtonList::markdown($data, $context);
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new ButtonsRule()];
    }
}
