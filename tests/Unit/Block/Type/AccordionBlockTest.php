<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\AccordionBlock;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;

#[CoversClass(AccordionBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class AccordionBlockTest extends TestCase
{
    public function testDescribesItself(): void
    {
        $type = new AccordionBlock();

        self::assertSame(['accordion', 'Accordion', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([[], ['background', 'width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData([], new PlainBlockContext()));
    }

    public function testRendersDetailsThatWorkWithoutJavaScript(): void
    {
        $type = new AccordionBlock();
        $data = ['items' => [['title' => 'Is it <open>?', 'html' => '<p>Yes.</p>'], ['title' => 'Until?', 'html' => '<p>Eight, see <a href="/hours">the hours</a>.</p>']]];

        self::assertSame(
            '<div class="block-accordion"><details class="block-accordion__item"><summary>Is it &lt;open&gt;?</summary><div class="block-accordion__content"><p>Yes.</p></div></details>'
            . '<details class="block-accordion__item"><summary>Until?</summary><div class="block-accordion__content"><p>Eight, see <a href="/hours">the hours</a>.</p></div></details></div>',
            $type->render($data, new PlainBlockContext()),
        );
        self::assertSame("**Is it \\<open\\>?**\n\nYes.\n\n**Until?**\n\nEight, see [the hours](https://demo.example/hours).", $type->renderMarkdown($data, new BlockFixture()->context()));
        self::assertSame(['', ''], [$type->render([], new PlainBlockContext()), $type->renderMarkdown([], new PlainBlockContext())]);
    }

    public function testEveryItemIsCleanedAndItsLinksChecked(): void
    {
        $checked = new BlockFixture([new AccordionBlock()])->validator()->validate([['type' => 'accordion', 'version' => 1, 'data' => ['items' => [
            ['title' => 'A', 'html' => '<p onclick="x()">Fine</p>'],
            ['title' => 'B', 'html' => '<p><a href="/a">click here</a></p>'],
        ]]]]);

        self::assertIsArray($checked->blocks[0]['data']['items']);
        self::assertSame(['title' => 'A', 'html' => '<p>Fine</p>'], $checked->blocks[0]['data']['items'][0]);
        self::assertSame(['/0/data/items/1/html'], array_map(static fn ($issue): string => $issue->fieldPointer(), $checked->issues));
    }
}
