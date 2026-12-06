<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\RichText;

#[CoversClass(RichText::class)]
#[UsesNamespace('SightPress\Core\Block\RichText')]
final class RichTextTest extends TestCase
{
    public function testCleansRichTextAndInlineRichTextAsTheBlocksKeepThem(): void
    {
        $richText = new RichText();

        self::assertSame('<p>Hi <strong>there</strong></p>', $richText->clean('<p onclick="x()">Hi <strong>there</strong></p><script>alert(1)</script>'));
        self::assertSame('One<br>Two', $richText->cleanInline('<p>One</p><p>Two</p>'));
    }
}
