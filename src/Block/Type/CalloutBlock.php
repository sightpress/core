<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\RichText\BlockRichText;
use SightPress\Core\Block\RichText\RichTextSanitizer;
use SightPress\Core\Block\Rule\RichTextLinksRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * A box that stands out from the text: information, a tip, a warning or something that went well. An icon and a
 * visible label in words say which, never the colour alone. It is a note (`role="note"`), not an alert: screen readers
 * don't read it out of turn.
 */
final readonly class CalloutBlock implements StyledBlockType
{
    public const array KINDS = ['info', 'tip', 'warning', 'success'];

    /** 24 × 24, drawn with `currentColor`. */
    private const array ICONS = [
        'info' => '<circle cx="12" cy="12" r="10"/><path d="M12 11v6M12 7v.5"/>',
        'tip' => '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z"/>',
        'warning' => '<path d="M12 3 2 21h20zM12 10v5M12 18v.5"/>',
        'success' => '<circle cx="12" cy="12" r="10"/><path d="m7 12.5 3.5 3.5L17 9"/>',
    ];

    public function __construct(private Translations $translations)
    {
    }

    public function name(): string
    {
        return 'callout';
    }

    public function label(): string
    {
        return 'Callout';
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
            'required' => ['kind', 'html'],
            'properties' => [
                'kind' => ['title' => 'Kind of callout', 'description' => 'Shown as a word and an icon at the start of the box.', 'enum' => self::KINDS, 'enumLabels' => ['info' => 'Info', 'tip' => 'Tip', 'warning' => 'Warning', 'success' => 'Success']],
                'title' => ['title' => 'Title', 'description' => 'Shown after the word, for example "Warning: The lift is closed".', 'type' => 'string', 'maxLength' => 200],
                'html' => ['title' => 'Text', 'description' => 'Written as HTML: paragraphs <p>, headings <h2> to <h6>, lists <ul>, <ol> and <li>, links <a href="…">, <strong> and <em>. Anything else is removed when you save.', 'type' => 'string', 'minLength' => 1, 'maxLength' => RichTextSanitizer::MAX_LENGTH, 'contentMediaType' => SchemaConstraints::HTML],
            ],
        ];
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
        $kind = self::kind($data);
        $title = trim(Html::text($data, 'title'));

        return '<div class="block-callout block-callout--' . $kind . '" role="note">'
            . '<p class="block-callout__label"><svg class="block-callout__icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . self::ICONS[$kind] . '</svg>'
            . '<strong>' . Html::e($this->word($kind, $context)) . ($title === '' ? '' : ' ' . Html::e($title)) . '</strong></p>'
            . '<div class="block-callout__text">' . Html::richText($data, 'html') . '</div></div>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $title = trim(Html::text($data, 'title'));
        $text = BlockRichText::markdown(Html::text($data, 'html'), $context);
        $markdown = '**' . Html::markdown($this->word(self::kind($data), $context) . ($title === '' ? '' : ' ' . $title)) . '**' . ($text === '' ? '' : "\n\n" . $text);

        return (string) preg_replace('/^> $/m', '>', (string) preg_replace('/^/m', '> ', $markdown));
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new RichTextLinksRule()];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return key-of<self::ICONS>
     */
    private static function kind(array $data): string
    {
        $kind = $data['kind'] ?? null;

        return is_string($kind) && isset(self::ICONS[$kind]) ? $kind : 'info';
    }

    private function word(string $kind, BlockContext $context): string
    {
        $label = match ($kind) {
            'tip' => new Message('Tip:'),
            'warning' => new Message('Warning:'),
            'success' => new Message('Success:'),
            default => new Message('Info:'),
        };

        return $this->translations->translate($label, [], $context->locale());
    }
}
