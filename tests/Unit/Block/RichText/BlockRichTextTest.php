<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\RichText;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\RichText\BlockRichText;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;

#[CoversClass(BlockRichText::class)]
#[UsesNamespace('SightPress\Core')]
final class BlockRichTextTest extends TestCase
{
    public function testMarkdownLinksAreAbsoluteOnASite(): void
    {
        self::assertSame('[Us](https://demo.example/about)', BlockRichText::markdown('<p><a href="/about">Us</a></p>', new BlockFixture()->context()));
        self::assertSame('[Us](/about)', BlockRichText::markdown('<p><a href="/about">Us</a></p>', new PlainBlockContext()));
    }

    public function testPlainTextKeepsWordsApart(): void
    {
        self::assertSame('One & two Three four', BlockRichText::plain("<p>One &amp; <em>two</em></p><ul><li>Three</li><li>four</li></ul>\n"));
    }
}
