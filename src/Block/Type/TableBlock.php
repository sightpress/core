<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\RichText\BlockRichText;
use SightPress\Core\Block\Rule\TableRule;
use SightPress\Core\Block\ShapedBlockType;
use SightPress\Core\Block\SiteBlockContext;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\TextDirection;
use SightPress\Core\Template\Translations;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\BlockVariant;
use SightPress\Module\Block\StyledBlockType;

/**
 * A data table (D56, ADR-0093): a caption, a row of column headings, an optional heading column, and rows of inline
 * rich text. It stays a real table at every width: a wide one scrolls inside its own region, which the keyboard can
 * reach and which is named by the caption, so the page never scrolls sideways. The stored shape is
 * {@see TableShape}.
 */
final readonly class TableBlock implements StyledBlockType, ShapedBlockType
{
    public function __construct(private Translations $translations)
    {
    }

    public function name(): string
    {
        return 'table';
    }

    public function label(): string
    {
        return 'Table';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return TableShape::schema();
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles(
            [new BlockVariant('plain', 'Plain'), new BlockVariant('striped', 'Striped'), new BlockVariant('compact', 'Compact')],
            [BlockOption::Width, BlockOption::Spacing],
        );
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function shapeProblems(array $data): array
    {
        return TableShape::problems($data);
    }

    public function render(array $data, BlockContext $context): string
    {
        $columns = self::columns($data);
        if ($columns === []) {
            return '';
        }
        $caption = trim(Html::text($data, 'caption'));
        $id = ($context instanceof SiteBlockContext ? $context->uniqueId('table') : 'table-' . substr(hash('xxh3', (string) json_encode($data)), 0, 8)) . '-caption';
        $rowHeadings = ($data['row_headings'] ?? false) === true;

        $head = '';
        foreach ($columns as [$heading, $align]) {
            $head .= '<th scope="col"' . self::alignClass($align) . '>' . Html::e($heading) . '</th>';
        }
        $body = '';
        foreach (TableShape::grid($data) as $cells) {
            $body .= '<tr>';
            foreach ($cells as $index => $html) {
                $tag = $rowHeadings && $index === 0 ? 'th' : 'td';
                $body .= '<' . $tag . ($tag === 'th' ? ' scope="row"' : '') . self::alignClass($columns[$index][1]) . '>' . ($html ?? '') . '</' . $tag . '>';
            }
            $body .= '</tr>';
        }

        $name = $caption === ''
            ? ' aria-label="' . Html::e($this->translations->translate(new Message('Table'), [], $context->locale())) . '"'
            : ' aria-labelledby="' . $id . '"';

        return '<div class="block-table" role="region" tabindex="0"' . $name . '><table>'
            . ($caption === '' ? '' : '<caption id="' . $id . '">' . Html::e($caption) . '</caption>')
            . '<thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    /**
     * The caption as a paragraph, then a pipe table. A `|` in a cell is escaped and a line break becomes `<br>`, so
     * every row stays on one line. Alignment follows the page's writing direction (`end` is right in English).
     */
    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $columns = self::columns($data);
        if ($columns === []) {
            return '';
        }
        $rtl = TextDirection::of($context->locale()) === 'rtl';
        $headings = [];
        $rule = [];
        foreach ($columns as [$heading, $align]) {
            $headings[] = self::markdownCell(Html::markdown($heading));
            $rule[] = match ($align) {
                'center' => ':---:',
                'end' => $rtl ? ':---' : '---:',
                default => $rtl ? '---:' : '---',
            };
        }
        $lines = [self::markdownRow($headings), self::markdownRow($rule)];
        foreach (TableShape::grid($data) as $cells) {
            $lines[] = self::markdownRow(array_map(
                static fn (?string $html): string => $html === null ? '' : self::markdownCell(BlockRichText::markdown($html, $context)),
                $cells,
            ));
        }
        $caption = trim(Html::text($data, 'caption'));

        return ($caption === '' ? '' : Html::markdown($caption) . "\n\n") . implode("\n", $lines);
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new TableRule()];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array{string, string}> each column's heading and alignment
     */
    private static function columns(array $data): array
    {
        $columns = [];
        foreach (Html::items($data, 'columns') as $column) {
            $columns[] = [trim(Html::text($column, 'heading')), Html::text($column, 'align')];
        }

        return $columns;
    }

    private static function alignClass(string $align): string
    {
        $align = Html::choice($align, ['center', 'end'], '');

        return $align === '' ? '' : ' class="block-table__cell--' . $align . '"';
    }

    /**
     * One cell of a pipe table: on one line, with `|` escaped.
     */
    private static function markdownCell(string $markdown): string
    {
        $markdown = str_replace("\\\n", '<br>', $markdown);

        return str_replace('|', '\|', trim((string) preg_replace('/\s*\n\s*/', ' ', $markdown)));
    }

    /**
     * @param list<string> $cells
     */
    private static function markdownRow(array $cells): string
    {
        return rtrim('| ' . implode(' | ', $cells) . ' |');
    }
}
