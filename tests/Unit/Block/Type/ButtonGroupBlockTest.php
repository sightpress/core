<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Rule\ButtonsRule;
use SightPress\Core\Block\Type\ButtonGroupBlock;
use SightPress\Core\Block\Type\ButtonList;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;

#[CoversClass(ButtonGroupBlock::class)]
#[CoversClass(ButtonList::class)]
#[CoversClass(ButtonsRule::class)]
#[UsesNamespace('SightPress\Core')]
final class ButtonGroupBlockTest extends TestCase
{
    private const array TWO = [['text' => 'Join', 'url' => '/join', 'style' => 'primary'], ['text' => 'Our books', 'url' => '/books', 'style' => 'secondary']];

    public function testDescribesItself(): void
    {
        $type = new ButtonGroupBlock();

        self::assertSame(['button_group', 'Buttons in a row', 1, null], [$type->name(), $type->label(), $type->version(), $type->structuredData([], new PlainBlockContext())]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame(['align', 'spacing'], array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options));
    }

    public function testIsAListOfLinks(): void
    {
        $type = new ButtonGroupBlock();

        self::assertSame('<ul class="block-button-group" role="list"><li><a class="button" href="/join">Join</a></li><li><a class="button button--secondary" href="/books">Our books</a></li></ul>', $type->render(['buttons' => self::TWO], new PlainBlockContext()));
        self::assertSame("- [Join](https://demo.example/join)\n- [Our books](https://demo.example/books)", $type->renderMarkdown(['buttons' => self::TWO], new BlockFixture()->context()));
        self::assertSame(['', ''], [$type->render([], new PlainBlockContext()), $type->renderMarkdown([], new PlainBlockContext())]);
    }

    public function testTwoOrThreeButtonsWithOnePrimaryAtMost(): void
    {
        $validator = new BlockFixture([new ButtonGroupBlock()])->validator();
        $block = static fn (array $buttons): array => [['type' => 'button_group', 'version' => 1, 'data' => ['buttons' => $buttons]]];

        self::assertSame([], $validator->validate($block(self::TWO))->issues);
        $issues = $validator->validate($block([self::TWO[0], self::TWO[0], ['text' => 'Click here', 'url' => '/', 'style' => 'primary']]))->issues;
        self::assertSame(['buttons.several_primary', 'buttons.text_vague'], array_map(static fn ($issue): string => $issue->issue->rule, $issues));
        self::assertSame('/0/data/buttons/1/style', $issues[0]->fieldPointer());
        foreach ([[self::TWO[0]], array_fill(0, 4, self::TWO[1])] as $buttons) {
            try {
                $validator->validate($block($buttons));
                self::fail('Accepted ' . count($buttons) . ' buttons.');
            } catch (InvalidBlocks $invalid) {
                self::assertSame('/0/data/buttons', $invalid->violations[0]->pointer);
            }
        }
    }
}
