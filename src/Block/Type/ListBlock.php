<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * A list without opening rich text: bulleted, numbered (from any number) or a checklist, whose items say in words
 * whether they are done. It is always a real `<ul>` or `<ol>`.
 */
final readonly class ListBlock implements StyledBlockType
{
    public const string BULLETED = 'bulleted';

    public const string NUMBERED = 'numbered';

    public const string CHECKLIST = 'checklist';

    public const int MAX_ITEMS = 100;

    public function __construct(private Translations $translations)
    {
    }

    public function name(): string
    {
        return 'list';
    }

    public function label(): string
    {
        return 'List';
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
            'required' => ['style', 'items'],
            'properties' => [
                'style' => ['title' => 'Kind of list', 'enum' => [self::BULLETED, self::NUMBERED, self::CHECKLIST], 'enumLabels' => ['bulleted' => 'Bulleted', 'numbered' => 'Numbered', 'checklist' => 'Checklist']],
                'start' => ['title' => 'First number', 'description' => 'Only used for a numbered list, which starts at 1 when this is empty.', 'type' => 'integer', 'minimum' => 0, 'maximum' => 100_000],
                'items' => [
                    'title' => 'List items',
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_ITEMS,
                    'items' => [
                        'title' => 'List item',
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text'],
                        'properties' => [
                            'text' => ['title' => 'Text', 'type' => 'string', 'minLength' => 1, 'maxLength' => 300, 'pattern' => '\\S'],
                            'done' => ['title' => 'Done (only used in a checklist)', 'type' => 'boolean'],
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
        $items = self::items($data);
        if ($items === []) {
            return '';
        }
        $style = $data['style'] ?? self::BULLETED;
        $html = '';
        foreach ($items as [$text, $done]) {
            $html .= $style === self::CHECKLIST
                ? '<li class="block-list__item' . ($done ? ' block-list__item--done' : '') . '"><span class="visually-hidden">' . Html::e($this->status($done, $context)) . ' </span>' . Html::e($text) . '</li>'
                : '<li>' . Html::e($text) . '</li>';
        }
        $start = self::start($data);

        return match ($style) {
            self::NUMBERED => '<ol class="block-list"' . ($start === 1 ? '' : ' start="' . $start . '"') . '>' . $html . '</ol>',
            self::CHECKLIST => '<ul class="block-list block-list--checklist" role="list">' . $html . '</ul>',
            default => '<ul class="block-list">' . $html . '</ul>',
        };
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $number = self::start($data);
        $lines = [];
        foreach (self::items($data) as $index => [$text, $done]) {
            $lines[] = match ($data['style'] ?? self::BULLETED) {
                self::NUMBERED => ($number + $index) . '. ',
                self::CHECKLIST => $done ? '- [x] ' : '- [ ] ',
                default => '- ',
            } . Html::markdown($text);
        }

        return implode("\n", $lines);
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array{string, bool}> the items with text
     */
    private static function items(array $data): array
    {
        $items = [];
        foreach (Html::items($data, 'items') as $item) {
            $text = trim(Html::text($item, 'text'));
            if ($text !== '') {
                $items[] = [$text, ($item['done'] ?? false) === true];
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function start(array $data): int
    {
        return is_int($data['start'] ?? null) ? max(0, $data['start']) : 1;
    }

    private function status(bool $done, BlockContext $context): string
    {
        return $this->translations->translate($done ? new Message('Done:') : new Message('To do:'), [], $context->locale());
    }
}
