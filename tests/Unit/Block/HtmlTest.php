<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Html;

#[CoversClass(Html::class)]
final class HtmlTest extends TestCase
{
    public function testEscapes(): void
    {
        self::assertSame('&lt;b&gt; &quot;a&quot; &amp; &apos;b&apos;', Html::e('<b> "a" & \'b\''));
        self::assertSame('5', Html::e(5));
        self::assertSame('', Html::e(['x']));
        self::assertSame('', Html::e(null));
    }

    public function testEscapesUrlsWithASafeScheme(): void
    {
        self::assertSame('https://example.org/?a=1&amp;b=&quot;2&quot;', Html::url('https://example.org/?a=1&b="2"'));
        self::assertSame('HTTP://example.org/', Html::url('HTTP://example.org/'));
        self::assertSame('mailto:a@example.org', Html::url('mailto:a@example.org'));
        self::assertSame('tel:+441234567890', Html::url('tel:+441234567890'));
        self::assertSame('/about-us#team', Html::url('/about-us#team'));
        self::assertSame('#top', Html::url('#top'));
        self::assertSame('page?x=a:b', Html::url('page?x=a:b'));
    }

    public function testRefusesUrlsThatCouldRunAScript(): void
    {
        self::assertSame('', Html::url('javascript:alert(1)'));
        self::assertSame('', Html::url(' JavaScript:alert(1)'));
        self::assertSame('', Html::url("java\tscript:alert(1)"));
        self::assertSame('', Html::url("\x01javascript:alert(1)"));
        self::assertSame('', Html::url('data:text/html,<script>alert(1)</script>'));
        self::assertSame('', Html::url('vbscript:msgbox(1)'));
        self::assertSame('', Html::url(['https://example.org/']));
    }

    public function testPicksOneOfTheChoices(): void
    {
        self::assertSame('large', Html::choice('large', ['small', 'large'], 'small'));
        self::assertSame('small', Html::choice('huge', ['small', 'large'], 'small'));
        self::assertSame('small', Html::choice(null, ['small', 'large'], 'small'));
    }

    public function testReadsTextFromData(): void
    {
        self::assertSame('Hi', Html::text(['a' => 'Hi'], 'a'));
        self::assertSame('', Html::text(['a' => 5], 'a'));
        self::assertSame('', Html::text([], 'a'));
        self::assertSame('<p>Hi</p>', Html::richText(['html' => '<p>Hi</p>'], 'html'));
        self::assertSame('', Html::richText([], 'html'));
    }

    public function testTurnsPlainTextIntoParagraphs(): void
    {
        $text = "  First <line>\r\nsecond line\n \n\n Next   para \n\n\n";

        self::assertSame('<p>First &lt;line&gt;<br>second line</p><p>Next   para</p>', Html::paragraphs($text));
        self::assertSame("First \\<line\\> second line\n\nNext para", Html::markdownParagraphs($text));
        self::assertSame('', Html::paragraphs(" \n "));
        self::assertSame("<p>Bad\u{FFFD}</p>", Html::paragraphs("Bad\xff"), 'invalid UTF-8 can\'t be split, so it stays one paragraph');
    }

    public function testEscapesMarkdown(): void
    {
        self::assertSame('\*Not\* \_bold\_ \# \[link\](x) \<b\> \`c\` a\\\\b', Html::markdown("  *Not* _bold_ #\n [link](x) <b> `c` a\\b "));
    }
}
