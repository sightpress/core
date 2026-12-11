<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\Rule\LinkTextRule;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Block\SiteBlockContext;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\BlockVariant;
use SightPress\Module\Block\StyledBlockType;

/**
 * Someone's words: a pull quote or a testimonial, with who said it and an optional link to the source.
 */
final class QuoteBlock implements StyledBlockType
{
    public function name(): string
    {
        return 'quote';
    }

    public function label(): string
    {
        return 'Quote';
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
            'required' => ['text'],
            'properties' => [
                'text' => ['title' => 'Quote', 'description' => 'The words themselves, without quotation marks. An empty line starts a new paragraph.', 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'pattern' => '\\S'],
                'name' => ['title' => 'Who said it', 'type' => 'string', 'maxLength' => 200],
                'role' => ['title' => 'Role or organisation', 'type' => 'string', 'maxLength' => 200],
                'source_text' => ['title' => 'Name of the source', 'description' => 'For example the title of the article or book the words come from.', 'type' => 'string', 'maxLength' => 200],
                'source_url' => ['title' => 'Link to the source', 'type' => 'string', 'maxLength' => 2000, 'format' => SchemaConstraints::FORMAT_LINK],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles(
            [new BlockVariant('plain', 'Plain'), new BlockVariant('large', 'Large'), new BlockVariant('card', 'Card')],
            [BlockOption::Align, BlockOption::Background, BlockOption::Width, BlockOption::Spacing],
        );
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $text = Html::text($data, 'text');
        if (trim($text) === '') {
            return '';
        }
        $url = Html::text($data, 'source_url');
        $cite = preg_match('#^https?://#i', $url) === 1 ? ' cite="' . Html::e($url) . '"' : '';
        $by = [];
        $who = self::who($data);
        if ($who !== '') {
            $by[] = '<span class="block-quote__who">' . Html::e($who) . '</span>';
        }
        $source = self::source($data);
        if ($source !== '') {
            $by[] = '<cite class="block-quote__source">' . ($url === '' ? Html::e($source) : '<a href="' . Html::url($url) . '">' . Html::e($source) . '</a>') . '</cite>';
        }

        return '<figure class="block-quote"><blockquote' . $cite . '>' . Html::paragraphs($text) . '</blockquote>'
            . ($by === [] ? '' : '<figcaption>' . implode(' ', $by) . '</figcaption>') . '</figure>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $text = Html::markdownParagraphs(Html::text($data, 'text'));
        if ($text === '') {
            return '';
        }
        $by = array_filter([Html::markdown(self::who($data)), self::markdownSource($data, $context)], static fn (string $part): bool => $part !== '');
        if ($by !== []) {
            $text .= "\n\n— " . implode(', ', $by);
        }

        return (string) preg_replace('/^> $/m', '>', (string) preg_replace('/^/m', '> ', $text));
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [new LinkTextRule('quote.source_vague', 'source_text')];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function who(array $data): string
    {
        return implode(', ', array_filter([trim(Html::text($data, 'name')), trim(Html::text($data, 'role'))], static fn (string $part): bool => $part !== ''));
    }

    /**
     * The name of the source or, for a link without one, the site it leads to.
     *
     * @param array<string, mixed> $data
     */
    private static function source(array $data): string
    {
        $text = trim(Html::text($data, 'source_text'));
        $url = Html::text($data, 'source_url');
        $host = parse_url($url, PHP_URL_HOST);

        return $text !== '' ? $text : (is_string($host) ? $host : $url);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function markdownSource(array $data, BlockContext $context): string
    {
        $source = Html::markdown(self::source($data));
        $url = Html::text($data, 'source_url');

        return $url === '' ? $source : '[' . $source . '](' . Html::markdownUrl($context instanceof SiteBlockContext ? $context->linkUrl($url) : $url) . ')';
    }
}
