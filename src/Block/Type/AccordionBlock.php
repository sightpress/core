<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\RichText\BlockRichText;
use SightPress\Core\Block\RichText\RichTextSanitizer;
use SightPress\Core\Block\Rule\RichTextLinksRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * Parts that open and close, each under its title. They are `<details>`, so they work without JavaScript, with every
 * keyboard and with find-in-page.
 */
final class AccordionBlock implements StyledBlockType
{
    public const int MAX_ITEMS = 50;

    public function name(): string
    {
        return 'accordion';
    }

    public function label(): string
    {
        return 'Accordion';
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
            'required' => ['items'],
            'properties' => [
                'items' => [
                    'title' => 'Parts',
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_ITEMS,
                    'items' => [
                        'title' => 'Part',
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['title', 'html'],
                        'properties' => [
                            'title' => ['title' => 'Title', 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '\\S'],
                            'html' => ['title' => 'Text', 'description' => 'Written as HTML: paragraphs <p>, headings <h2> to <h6>, lists <ul>, <ol> and <li>, links <a href="…">, <strong> and <em>. Anything else is removed when you save.', 'type' => 'string', 'minLength' => 1, 'maxLength' => RichTextSanitizer::MAX_LENGTH, 'contentMediaType' => SchemaConstraints::HTML],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([], [BlockOption::Background, BlockOption::Width, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $items = '';
        foreach (Html::items($data, 'items') as $item) {
            $items .= '<details class="block-accordion__item"><summary>' . Html::e(Html::text($item, 'title')) . '</summary><div class="block-accordion__content">' . Html::richText($item, 'html') . '</div></details>';
        }

        return $items === '' ? '' : '<div class="block-accordion">' . $items . '</div>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $parts = [];
        foreach (Html::items($data, 'items') as $item) {
            $parts[] = trim('**' . Html::markdown(Html::text($item, 'title')) . "**\n\n" . BlockRichText::markdown(Html::text($item, 'html'), $context));
        }

        return implode("\n\n", $parts);
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new RichTextLinksRule('items', 'html')];
    }
}
