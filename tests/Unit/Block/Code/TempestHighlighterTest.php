<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Code;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Code\TempestHighlighter;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Module\Block\CodeToken;
use SightPress\Module\Block\CodeTokenKind;

#[CoversClass(TempestHighlighter::class)]
#[CoversClass(CodeLanguages::class)]
#[UsesNamespace('SightPress\Core')]
final class TempestHighlighterTest extends TestCase
{
    public function testEveryLanguageGivesTheCodeBackExactly(): void
    {
        $catalogue = new CodeLanguageCatalogue(CodeLanguages::all());
        $codes = [
            "<?php\n\n\$a = ['b' => 1.5]; // é ü 日本\necho \"<script>alert('&amp;')</script>\";\n",
            "\n\n  leading breaks\tand tabs  \n\n",
            "key: 'value' # comment\n- \"a < b && c > d\"\n",
            "const x = await fetch(`/a/\${b}`);\n/* a\n * comment\n */\n",
            "SELECT a FROM b WHERE c = 'd' -- e\n",
            '<p class="a">{{ site.name }}</p>',
        ];
        foreach (array_keys($catalogue->labels()) as $language) {
            foreach ($codes as $code) {
                self::assertSame($code, implode('', array_map(static fn (CodeToken $token): string => $token->text, $catalogue->tokens($code, (string) $language))), (string) $language);
            }
        }
    }

    public function testSaysWhatEachPieceIs(): void
    {
        $tokens = [...new TempestHighlighter()->highlight('return $a; // why', 'php')];

        self::assertEquals(new CodeToken('return', CodeTokenKind::Keyword), $tokens[0]);
        self::assertContainsEquals(new CodeToken('// why', CodeTokenKind::Comment), $tokens);
        self::assertContainsEquals(new CodeToken("'a'", CodeTokenKind::String), [...new TempestHighlighter()->highlight("x = 'a'", 'python')]);
    }

    public function testCodeWithTheLibrarysOwnMarksIsShownAsItIs(): void
    {
        $code = 'echo 1; // {:hl-type: hidden :}';

        self::assertEquals([new CodeToken($code)], new CodeLanguageCatalogue(CodeLanguages::all())->tokens($code, 'php'));
    }

    public function testTwoThousandLinesAreQuick(): void
    {
        $catalogue = new CodeLanguageCatalogue(CodeLanguages::all());
        $code = str_repeat("\$name = strtoupper('value'); // comment\n", 2000);
        $start = hrtime(true);
        $tokens = $catalogue->tokens($code, 'php');

        self::assertGreaterThan(2000, count($tokens));
        self::assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
    }
}
