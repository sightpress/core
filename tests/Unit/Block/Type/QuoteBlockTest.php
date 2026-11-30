<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Type\QuoteBlock;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;

#[CoversClass(\SightPress\Core\Block\Html::class)]
#[CoversClass(QuoteBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class QuoteBlockTest extends TestCase
{
    public function testDescribesItself(): void
    {
        $type = new QuoteBlock();

        self::assertSame(['quote', 'Quote', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([['plain', 'large', 'card'], ['align', 'background', 'width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData([], new PlainBlockContext()));
    }

    public function testRendersAFigureWithWhoSaidItAndTheSource(): void
    {
        $type = new QuoteBlock();
        $context = new PlainBlockContext();

        self::assertSame(
            '<figure class="block-quote"><blockquote cite="https://example.org/?a=1&amp;b=2"><p>Books &lt;are&gt; doors.</p><p>Open them.</p></blockquote><figcaption><span class="block-quote__who">Ada, Reader</span> <cite class="block-quote__source"><a href="https://example.org/?a=1&amp;b=2">On doors</a></cite></figcaption></figure>',
            $type->render(['text' => "Books <are> doors.\n\nOpen them.", 'name' => 'Ada', 'role' => 'Reader', 'source_text' => 'On doors', 'source_url' => 'https://example.org/?a=1&b=2'], $context),
        );
        self::assertSame('<figure class="block-quote"><blockquote><p>Alone.</p></blockquote></figure>', $type->render(['text' => 'Alone.'], $context));
        self::assertSame('<figure class="block-quote"><blockquote><p>A</p></blockquote><figcaption><cite class="block-quote__source">A book</cite></figcaption></figure>', $type->render(['text' => 'A', 'source_text' => 'A book'], $context));
        self::assertStringContainsString('<blockquote cite="https://example.org/x"><p>A</p></blockquote><figcaption><cite class="block-quote__source"><a href="https://example.org/x">example.org</a>', $type->render(['text' => 'A', 'source_url' => 'https://example.org/x'], $context));
        self::assertStringContainsString('<blockquote><p>A</p></blockquote><figcaption><cite class="block-quote__source"><a href="/about">/about</a>', $type->render(['text' => 'A', 'source_url' => '/about'], $context));
        self::assertSame('', $type->render(['text' => ' '], $context));
    }

    public function testMarkdownIsAQuote(): void
    {
        $type = new QuoteBlock();

        self::assertSame("> Books.\n>\n> Doors.\n>\n> — Ada, [On doors](https://demo.example/about)", $type->renderMarkdown(['text' => "Books.\n\nDoors.", 'name' => 'Ada', 'source_text' => 'On doors', 'source_url' => '/about'], new BlockFixture()->context()));
        self::assertSame("> A\n>\n> — [On doors](/about)", $type->renderMarkdown(['text' => 'A', 'source_text' => 'On doors', 'source_url' => '/about'], new PlainBlockContext()));
        self::assertSame("> A\n>\n> — A book", $type->renderMarkdown(['text' => 'A', 'source_text' => 'A book'], new PlainBlockContext()));
        self::assertSame('> A', $type->renderMarkdown(['text' => 'A'], new PlainBlockContext()));
        self::assertSame('', $type->renderMarkdown([], new PlainBlockContext()));
    }

    public function testItsDataIsChecked(): void
    {
        $validator = new BlockFixture([new QuoteBlock()])->validator();
        $block = static fn (array $data): array => [['type' => 'quote', 'version' => 1, 'data' => $data]];

        self::assertSame(['quote.source_vague'], array_map(static fn ($issue): string => $issue->issue->rule, $validator->validate($block(['text' => 'A', 'source_text' => 'Read more']))->issues));
        foreach ([['text' => ' '], ['name' => 'Ada'], ['text' => 'A', 'source_url' => 'javascript:alert(1)'], ['text' => 'A', 'other' => 1]] as $data) {
            try {
                $validator->validate($block($data));
                self::fail('Accepted ' . json_encode($data));
            } catch (InvalidBlocks $invalid) {
                self::assertCount(1, $invalid->violations);
            }
        }
    }
}
