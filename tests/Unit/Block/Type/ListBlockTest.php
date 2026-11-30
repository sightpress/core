<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Type\ListBlock;
use SightPress\Core\Page\SearchText;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;
use Symfony\Component\Translation\Translator;

#[CoversClass(ListBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class ListBlockTest extends TestCase
{
    public function testDescribesItself(): void
    {
        $type = new ListBlock(new Translations(new Translator('en-GB')));

        self::assertSame(['list', 'List', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([[], ['background', 'width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData([], new PlainBlockContext()));
    }

    public function testRendersRealLists(): void
    {
        $type = new ListBlock(new Translations(new Translator('en-GB')));
        $context = new PlainBlockContext();
        $items = [['text' => 'Books & maps'], ['text' => ' '], ['text' => 'Music', 'done' => true]];

        self::assertSame('<ul class="block-list"><li>Books &amp; maps</li><li>Music</li></ul>', $type->render(['style' => 'bulleted', 'items' => $items], $context));
        self::assertSame('<ol class="block-list"><li>Books &amp; maps</li><li>Music</li></ol>', $type->render(['style' => 'numbered', 'items' => $items], $context));
        self::assertSame('<ol class="block-list" start="5"><li>Books &amp; maps</li><li>Music</li></ol>', $type->render(['style' => 'numbered', 'start' => 5, 'items' => $items], $context));
        self::assertSame(
            '<ul class="block-list block-list--checklist" role="list"><li class="block-list__item"><span class="visually-hidden">To do: </span>Books &amp; maps</li><li class="block-list__item block-list__item--done"><span class="visually-hidden">Done: </span>Music</li></ul>',
            $type->render(['style' => 'checklist', 'items' => $items], $context),
        );
        self::assertSame('', $type->render(['items' => []], $context));
        self::assertSame([], $type->a11yRules());
    }

    public function testMarkdown(): void
    {
        $type = new ListBlock(new Translations(new Translator('en-GB')));
        $context = new PlainBlockContext();
        $items = [['text' => 'Books *'], ['text' => 'Music', 'done' => true]];

        self::assertSame("- Books \\*\n- Music", $type->renderMarkdown(['items' => $items], $context));
        self::assertSame("3. Books \\*\n4. Music", $type->renderMarkdown(['style' => 'numbered', 'start' => 3, 'items' => $items], $context));
        self::assertSame("- [ ] Books \\*\n- [x] Music", $type->renderMarkdown(['style' => 'checklist', 'items' => $items], $context));
        self::assertSame('Books Music', SearchText::fromMarkdown("- [ ] Books\n- [x] Music"));
    }

    public function testRefusesEmptyItemsAndEmptyLists(): void
    {
        $validator = new BlockFixture([new ListBlock(new Translations(new Translator('en-GB')))])->validator();
        foreach ([['style' => 'bulleted', 'items' => []], ['style' => 'bulleted', 'items' => [['text' => ' ']]], ['style' => 'letters', 'items' => [['text' => 'A']]]] as $data) {
            try {
                $validator->validate([['type' => 'list', 'version' => 1, 'data' => $data]]);
                self::fail('Accepted ' . json_encode($data));
            } catch (InvalidBlocks $invalid) {
                self::assertCount(1, $invalid->violations);
            }
        }
    }
}
