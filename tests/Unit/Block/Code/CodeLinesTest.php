<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Code;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Code\CodeLines;
use SightPress\Module\Block\CodeToken;
use SightPress\Module\Block\CodeTokenKind;

#[CoversClass(CodeLines::class)]
#[UsesNamespace('SightPress\Core')]
final class CodeLinesTest extends TestCase
{
    public function testEscapesEveryToken(): void
    {
        self::assertSame(
            '<span class="code-keyword">&lt;script&gt;</span> a &amp;&amp; <span class="code-keyword">b</span>+',
            CodeLines::html([new CodeToken('<script>', CodeTokenKind::Keyword), new CodeToken(' a && '), new CodeToken('b', CodeTokenKind::Tag), new CodeToken('+', CodeTokenKind::Operator)], false, 1, [], 'highlighted:'),
        );
        self::assertSame('', CodeLines::html([], false, 1, [], ''));
    }

    public function testNumbersAndHighlightsLinesAlsoInsideATokenOfSeveral(): void
    {
        self::assertSame(
            '<span class="block-code__line" data-line="9"><span class="code-comment">/* a</span>' . "\n" . '</span>'
            . '<span class="block-code__line block-code__line--highlighted" data-line="10"><span class="visually-hidden" data-code-note>highlighted: </span><span class="code-comment">b */</span>' . "\n" . '</span>'
            . '<span class="block-code__line" data-line="11">' . "\n" . '</span><span class="block-code__line" data-line="12">c' . "\n" . '</span>',
            CodeLines::html([new CodeToken("/* a\nb */", CodeTokenKind::Comment), new CodeToken("\n\nc\n")], true, 9, [10 => true], 'highlighted:'),
        );
        self::assertSame('<span class="block-code__line block-code__line--highlighted"><span class="visually-hidden" data-code-note>highlighted: </span>a' . "\n" . '</span>', CodeLines::html([new CodeToken('a')], false, 1, [1 => true], 'highlighted:'));
    }

    public function testReadsRangesOfLines(): void
    {
        self::assertSame([3, 4, 5, 9], array_keys(CodeLines::numbers('3-5, 9')));
        self::assertSame([], CodeLines::numbers(''));
        self::assertSame([7], array_keys(CodeLines::numbers('x,7,5-2')));
    }
}
