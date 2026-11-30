<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\CalloutBlock;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;
use Symfony\Component\Translation\Translator;

#[CoversClass(CalloutBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class CalloutBlockTest extends TestCase
{
    public function testDescribesItself(): void
    {
        $type = new CalloutBlock(new Translations(new Translator('en-GB')));

        self::assertSame(['callout', 'Callout', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([[], ['width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData([], new PlainBlockContext()));
    }

    public function testAnIconAndAWordSayWhatItIs(): void
    {
        $type = new CalloutBlock(new Translations(new Translator('en-GB')));
        $words = ['info' => 'Info:', 'tip' => 'Tip:', 'warning' => 'Warning:', 'success' => 'Success:', 'unknown' => 'Info:'];
        foreach ($words as $kind => $word) {
            $html = $type->render(['kind' => $kind, 'html' => '<p>Text</p>'], new PlainBlockContext());
            self::assertStringContainsString('role="note"><p class="block-callout__label"><svg class="block-callout__icon"', $html);
            self::assertStringContainsString('aria-hidden="true" focusable="false">', $html);
            self::assertStringContainsString('<strong>' . $word . '</strong></p><div class="block-callout__text"><p>Text</p></div></div>', $html);
        }
        self::assertStringContainsString('<div class="block-callout block-callout--info"', $type->render([], new PlainBlockContext()));
        self::assertStringContainsString('<strong>Tip: Come &lt;early&gt;</strong>', $type->render(['kind' => 'tip', 'title' => 'Come <early>', 'html' => ''], new PlainBlockContext()));
    }

    public function testMarkdownSaysTheWord(): void
    {
        $type = new CalloutBlock(new Translations(new Translator('en-GB')));

        self::assertSame("> **Warning: The lift**\n>\n> It is closed.\n>\n> Use the [ramp](/ramp).", $type->renderMarkdown(['kind' => 'warning', 'title' => 'The lift', 'html' => '<p>It is closed.</p><p>Use the <a href="/ramp">ramp</a>.</p>'], new PlainBlockContext()));
        self::assertSame('> **Tip:**', $type->renderMarkdown(['kind' => 'tip'], new PlainBlockContext()));
    }

    public function testTheWordIsInTheLanguageOfThePage(): void
    {
        $translations = Translations::fromDirectories([dirname(__DIR__, 4) . '/resources/translations']);

        self::assertSame('> **Aviso:**', new CalloutBlock($translations)->renderMarkdown(['kind' => 'warning'], new BlockFixture()->context('pt-BR')));
    }

    public function testItsTextIsCleanedAndItsLinksChecked(): void
    {
        $checked = new BlockFixture([new CalloutBlock(new Translations(new Translator('en-GB')))])->validator()->validate([['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'info', 'html' => '<p>Hi<script>x</script> <a href="/a"></a></p>']]]);

        self::assertSame('<p>Hi <a href="/a"></a></p>', $checked->blocks[0]['data']['html']);
        self::assertSame('rich_text.link_empty', $checked->issues[0]->issue->rule);
        self::assertSame('/0/data/html', $checked->issues[0]->fieldPointer());
    }
}
