<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Code\CodeLines;
use SightPress\Core\Block\Html;
use SightPress\Core\Block\Rule\CodeVariantsRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Core\Template\AssetUrls;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\BlockVariant;
use SightPress\Module\Block\StyledBlockType;

/**
 * Code, in one or more languages the reader picks from. It is stored as plain text and escaped when it is shown, so a
 * `<script>` in it is read, never run; highlighting happens on the server and is only decoration. Without JavaScript
 * every version is shown, each after its name; `code.js` makes tabs of them, adds nothing to the reading order, and
 * shows the copy buttons. Long lines scroll in a region the keyboard can reach. Nothing in code is a placeholder.
 */
final readonly class CodeBlock implements StyledBlockType
{
    public const int MAX_VARIANTS = 10;

    public const int MAX_LENGTH = 100_000;

    /** The storage key `code.js` keeps the reader's language under. */
    public const string STORAGE_KEY = 'sightpress_code_language';

    public function __construct(
        private CodeLanguageCatalogue $languages,
        private Translations $translations,
        private AssetUrls $assets,
    ) {
    }

    public function name(): string
    {
        return 'code';
    }

    public function label(): string
    {
        return 'Code';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        $labels = $this->languages->labels();

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['variants'],
            'properties' => [
                'variants' => [
                    'title' => 'Versions',
                    'description' => 'The same code in each language you want to show. Readers pick the one they use.',
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_VARIANTS,
                    'items' => [
                        'title' => 'Version',
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['language', 'code'],
                        'properties' => [
                            'language' => ['title' => 'Programming language', 'enum' => array_keys($labels), 'enumLabels' => $labels],
                            'label' => ['title' => 'Name of the version', 'description' => 'The name of the language when this is empty.', 'type' => 'string', 'maxLength' => 60],
                            'filename' => ['title' => 'File name', 'type' => 'string', 'maxLength' => 200],
                            'code' => ['title' => 'Code', 'description' => 'Shown exactly as you write it.', 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_LENGTH, 'format' => SchemaConstraints::FORMAT_CODE],
                            'highlight_lines' => ['title' => 'Lines to highlight', 'description' => 'Numbers and ranges, for example 3-5,9.', 'type' => 'string', 'maxLength' => 200, 'pattern' => '^\s*\d{1,6}(\s*-\s*\d{1,6})?(\s*,\s*\d{1,6}(\s*-\s*\d{1,6})?)*\s*$'],
                        ],
                    ],
                ],
                'caption' => ['title' => 'Caption', 'description' => 'Shown under the code, for everyone.', 'type' => 'string', 'maxLength' => 500],
                'line_numbers' => ['title' => 'Show line numbers', 'type' => 'boolean'],
                'start_line' => ['title' => 'Number of the first line', 'description' => 'It is 1 when this is empty.', 'type' => 'integer', 'minimum' => 1, 'maximum' => 900_000],
                'wrap' => ['title' => 'Wrap long lines instead of scrolling sideways', 'type' => 'boolean'],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([new BlockVariant('plain', 'Plain'), new BlockVariant('card', 'Card')], [BlockOption::Width, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $variants = Html::items($data, 'variants');
        if ($variants === []) {
            return '';
        }
        $caption = trim(Html::text($data, 'caption'));
        $several = count($variants) > 1;
        $html = '';
        foreach ($variants as $variant) {
            $html .= $this->variant($variant, $data, $caption, $several, $context);
        }

        return '<figure class="block-code' . (($data['wrap'] ?? false) === true ? ' block-code--wrap' : '') . '" data-code'
            . ($several ? ' data-code-tabs="' . Html::e($this->words(new Message('Versions of this code'), $context)) . '"' : '') . '>' . $html
            . ($caption === '' ? '' : '<figcaption>' . Html::e($caption) . '</figcaption>')
            . '</figure><script type="module" src="' . Html::e($this->assets->url('js/code.js')) . '"></script>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $variants = Html::items($data, 'variants');
        $parts = [];
        foreach ($variants as $variant) {
            $code = rtrim(Html::text($variant, 'code'), "\n");
            preg_match_all('/`{3,}/', $code, $fences);
            $fence = str_repeat('`', max([3, ...array_map(static fn (string $run): int => strlen($run) + 1, $fences[0])]));
            $language = Html::text($variant, 'language');
            $parts[] = (count($variants) > 1 ? '**' . Html::markdown($this->nameOf($variant)) . "**\n\n" : '')
                . $fence . ($language === CodeLanguages::PLAIN ? '' : $language) . "\n" . $code . "\n" . $fence;
        }
        $caption = trim(Html::text($data, 'caption'));
        if ($caption !== '' && $parts !== []) {
            $parts[] = '_' . Html::markdown($caption) . '_';
        }

        return implode("\n\n", $parts);
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new CodeVariantsRule($this->languages)];
    }

    /**
     * @param array<string, mixed> $variant
     * @param array<string, mixed> $data
     */
    private function variant(array $variant, array $data, string $caption, bool $several, BlockContext $context): string
    {
        $language = Html::text($variant, 'language');
        $name = $this->nameOf($variant);
        $filename = trim(Html::text($variant, 'filename'));
        $numbers = ($data['line_numbers'] ?? false) === true;
        $start = is_int($data['start_line'] ?? null) ? $data['start_line'] : 1;
        $code = CodeLines::html(
            $this->languages->tokens(Html::text($variant, 'code'), $language),
            $numbers,
            $start,
            CodeLines::numbers(Html::text($variant, 'highlight_lines')),
            $this->words(new Message('highlighted:'), $context),
        );
        $region = $filename !== '' ? $filename : new Message('{language} code', ['language' => $name]);
        $region = is_string($region) ? $region : $this->words($region, $context);

        return '<div class="block-code__variant" data-code-language="' . Html::e($language) . '" data-code-name="' . Html::e($name) . '">'
            . ($several ? '<p class="block-code__label" data-code-label>' . Html::e($name) . '</p>' : '')
            . ($filename === '' ? '' : '<p class="block-code__filename">' . Html::e($filename) . '</p>')
            . '<div class="block-code__scroll" role="region" tabindex="0" aria-label="' . Html::e($caption === '' ? $region : $region . ': ' . $caption) . '">'
            . '<pre><code class="language-' . Html::e($language) . ($numbers ? ' block-code__numbered' : '') . '" translate="no">' . $code . '</code></pre></div>'
            . '<p class="block-code__actions"><button type="button" class="block-code__copy" data-code-copy data-code-copied="' . Html::e($this->words(new Message('Copied'), $context)) . '" data-code-failed="' . Html::e($this->words(new Message('It could not be copied. Select the code and copy it yourself.'), $context)) . '" hidden>'
            . Html::e($this->words(new Message('Copy {language} code', ['language' => $name]), $context)) . '</button>'
            . '<span role="status" data-code-status></span></p></div>';
    }

    /**
     * @param array<string, mixed> $variant
     */
    private function nameOf(array $variant): string
    {
        $label = trim(Html::text($variant, 'label'));
        $language = Html::text($variant, 'language');

        return $label !== '' ? $label : ($this->languages->get($language)->label ?? $language);
    }

    private function words(Message $message, BlockContext $context): string
    {
        return $this->translations->translate($message, [], $context->locale());
    }
}
