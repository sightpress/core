<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Rule\CodeVariantsRule;
use SightPress\Core\Block\Type\CodeBlock;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Core\Template\AssetUrls;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Core\Theme\Color;
use SightPress\Core\Theme\TokenStylesheet;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;
use SightPress\Theme\Token\CodeTokens;
use Symfony\Component\Translation\Translator;

#[CoversClass(CodeBlock::class)]
#[CoversClass(\SightPress\Core\Block\Schema\SchemaConstraints::class)]
#[CoversClass(CodeVariantsRule::class)]
#[UsesNamespace('SightPress\Core')]
final class CodeBlockTest extends TestCase
{
    private CodeBlock $type;

    protected function setUp(): void
    {
        $this->type = new CodeBlock(new CodeLanguageCatalogue(CodeLanguages::all()), new Translations(new Translator('en-GB')), new AssetUrls());
    }

    public function testDescribesItself(): void
    {
        self::assertSame(['code', 'Code', 1, null], [$this->type->name(), $this->type->label(), $this->type->version(), $this->type->structuredData([], new PlainBlockContext())]);
        self::assertSame(['a' => 1], $this->type->upgradeData(1, ['a' => 1]));
        self::assertSame(['width', 'spacing'], array_map(static fn (BlockOption $option): string => $option->value, $this->type->styles()->options));
        self::assertSame(['plain', 'card'], array_map(static fn (BlockVariant $variant): string => $variant->name, $this->type->styles()->variants));
        self::assertSame(['', ''], [$this->type->render([], new PlainBlockContext()), $this->type->renderMarkdown([], new PlainBlockContext())]);
    }

    public function testOneVersionIsAFigureWithTheCodeEscaped(): void
    {
        $html = $this->type->render(['variants' => [['language' => 'plaintext', 'code' => "<script>alert(1)</script>\n  {{ site.name }}"]], 'caption' => 'An <b>example</b>'], new PlainBlockContext());

        self::assertStringStartsWith('<figure class="block-code" data-code><div class="block-code__variant" data-code-language="plaintext" data-code-name="Plain text"><div class="block-code__scroll" role="region" tabindex="0" aria-label="Plain text code: An &lt;b&gt;example&lt;/b&gt;"><pre><code class="language-plaintext" translate="no">&lt;script&gt;alert(1)&lt;/script&gt;' . "\n" . '  {{ site.name }}</code></pre></div>', $html);
        self::assertStringContainsString(' hidden>Copy Plain text code</button><span role="status" data-code-status></span>', $html);
        self::assertStringEndsWith('<figcaption>An &lt;b&gt;example&lt;/b&gt;</figcaption></figure><script type="module" src="/assets/js/code.js"></script>', $html);
        self::assertStringNotContainsString('data-code-tabs', $html);
    }

    public function testTheScriptHasTheDeploymentsVersion(): void
    {
        $type = new CodeBlock(new CodeLanguageCatalogue(CodeLanguages::all()), new Translations(new Translator('en-GB')), new AssetUrls('/assets/', 'v1'));

        self::assertStringEndsWith('</figure><script type="module" src="/assets/js/code.js?v=v1"></script>', $type->render(['variants' => [['language' => 'plaintext', 'code' => 'x']]], new PlainBlockContext()));
    }

    public function testSeveralVersionsEachHaveTheirNameOnThePage(): void
    {
        $html = $this->type->render(['wrap' => true, 'line_numbers' => true, 'start_line' => 5, 'variants' => [
            ['language' => 'php', 'code' => 'echo 1;', 'filename' => 'a.php', 'highlight_lines' => '5'],
            ['language' => 'bash', 'label' => 'cURL', 'code' => 'curl a'],
        ]], new PlainBlockContext());

        self::assertStringContainsString('<figure class="block-code block-code--wrap" data-code data-code-tabs="Versions of this code">', $html);
        self::assertStringContainsString('<p class="block-code__label" data-code-label>PHP</p><p class="block-code__filename">a.php</p>', $html);
        self::assertStringContainsString('<p class="block-code__label" data-code-label>cURL</p>', $html);
        self::assertStringContainsString('aria-label="a.php"', $html);
        self::assertStringContainsString('aria-label="cURL code"', $html);
        self::assertStringContainsString('<code class="language-php block-code__numbered" translate="no"><span class="block-code__line block-code__line--highlighted" data-line="5"><span class="visually-hidden" data-code-note>highlighted: </span><span class="code-keyword">echo</span>', $html);
        self::assertSame(1, substr_count($html, 'code.js'));
        self::assertStringNotContainsString('style=', $html);
    }

    public function testMarkdownIsFencedWithMoreBackticksThanTheCodeHas(): void
    {
        self::assertSame("**PHP**\n\n```php\necho 1;\n```\n\n**cURL**\n\n`````bash\n````\ncurl\n````\n`````\n\n_Two_", $this->type->renderMarkdown(['caption' => 'Two', 'variants' => [
            ['language' => 'php', 'code' => "echo 1;\n"], ['language' => 'bash', 'label' => 'cURL', 'code' => "````\ncurl\n````"],
        ]], new PlainBlockContext()));
        self::assertSame("```\na\n```", $this->type->renderMarkdown(['variants' => [['language' => 'plaintext', 'code' => 'a']]], new PlainBlockContext()));
        self::assertStringContainsString('**cobol**', $this->type->renderMarkdown(['variants' => [['language' => 'cobol', 'code' => 'a'], ['language' => 'php', 'code' => 'a']]], new PlainBlockContext()), 'a language of a module that is off');
    }

    public function testKeepsTheCodeExactlyAndRefusesControlCharacters(): void
    {
        $validator = new BlockFixture([$this->type])->validator();
        $block = static fn (string $code): array => [['type' => 'code', 'version' => 1, 'data' => ['variants' => [['language' => 'php', 'code' => $code]]]]];
        $code = "\n\t<b>x</b>  \n";

        self::assertSame([['language' => 'php', 'code' => $code]], $validator->validate($block($code))->blocks[0]['data']['variants']);
        foreach (["a\x00b", "a\x1b[31m", '', str_repeat('a', CodeBlock::MAX_LENGTH + 1)] as $bad) {
            try {
                $validator->validate($block($bad));
                self::fail('Accepted bad code.');
            } catch (InvalidBlocks $invalid) {
                self::assertSame('/0/data/variants/0/code', $invalid->violations[0]->pointer);
            }
        }
    }

    public function testVersionsCanBeToldApart(): void
    {
        $rule = $this->type->a11yRules()[0];
        $check = static fn (array ...$variants): array => array_map(static fn ($issue): array => [$issue->rule, $issue->field], $rule->check(['variants' => $variants]));

        self::assertSame([], $check(['language' => 'php'], ['language' => 'php', 'label' => 'PHP 7']));
        self::assertSame([['code.label_repeated', '/variants/1/label']], $check(['language' => 'php'], ['language' => 'bash', 'label' => ' php ']));
        self::assertSame([['code.language_missing', '/variants/1/language']], $check(['language' => 'cobol'], ['language' => 'plaintext']));
        self::assertSame([], $check(['language' => 'plaintext']));
    }

    public function testEveryColourOfThePaletteIsReadableOnBothBackgrounds(): void
    {
        $css = (string) file_get_contents(TokenStylesheet::BLOCK_STYLES);
        preg_match_all('/:where\(:root\) \{([^}]+)\}/', $css, $blocks);
        self::assertCount(2, $blocks[1], 'light and dark');
        foreach ($blocks[1] as $block) {
            preg_match_all('/--color-(code-[a-z]+): (#[0-9a-f]{6});/', $block, $found);
            $colours = array_combine($found[1], $found[2]);
            self::assertSame(CodeTokens::COLORS, array_values(array_intersect(CodeTokens::COLORS, array_keys($colours))));
            foreach ([CodeTokens::BACKGROUND, CodeTokens::HIGHLIGHT] as $background) {
                foreach ([CodeTokens::TEXT, ...CodeTokens::TOKENS] as $text) {
                    self::assertGreaterThanOrEqual(4.5, Color::fromHex($colours[$text])->contrastWith(Color::fromHex($colours[$background])), $text . ' on ' . $background);
                }
            }
        }
    }
}
