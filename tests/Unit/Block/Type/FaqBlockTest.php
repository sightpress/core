<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\FaqBlock;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;

#[CoversClass(\SightPress\Core\Block\DefaultBlockRenderer::class)]
#[CoversClass(\SightPress\Core\Block\Rule\RichTextLinksRule::class)]
#[CoversClass(\SightPress\Core\Block\Html::class)]
#[CoversClass(FaqBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class FaqBlockTest extends TestCase
{
    public function testDescribesItself(): void
    {
        $type = new FaqBlock();

        self::assertSame(['faq', 'Questions and answers', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([[], ['background', 'width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData([], new PlainBlockContext()));
    }

    public function testRendersDetailsThatWorkWithoutJavaScript(): void
    {
        $type = new FaqBlock();
        $data = ['items' => [['question' => 'Is it <open>?', 'answer' => '<p>Yes.</p>'], ['question' => 'Until?', 'answer' => '<p>Eight, see <a href="/hours">the hours</a>.</p>']]];

        self::assertSame(
            '<div class="block-accordion block-faq"><details class="block-accordion__item"><summary>Is it &lt;open&gt;?</summary><div class="block-accordion__content"><p>Yes.</p></div></details>'
            . '<details class="block-accordion__item"><summary>Until?</summary><div class="block-accordion__content"><p>Eight, see <a href="/hours">the hours</a>.</p></div></details></div>',
            $type->render($data, new PlainBlockContext()),
        );
        self::assertSame("**Is it \\<open\\>?**\n\nYes.\n\n**Until?**\n\nEight, see [the hours](https://demo.example/hours).", $type->renderMarkdown($data, new BlockFixture()->context()));
        self::assertSame(['', ''], [$type->render([], new PlainBlockContext()), $type->renderMarkdown([], new PlainBlockContext())]);
    }

    public function testEveryItemIsCleanedAndItsLinksChecked(): void
    {
        $checked = new BlockFixture([new FaqBlock()])->validator()->validate([['type' => 'faq', 'version' => 1, 'data' => ['items' => [
            ['question' => 'A', 'answer' => '<p onclick="x()">Fine</p>'],
            ['question' => 'B', 'answer' => '<p><a href="/a">click here</a></p>'],
        ]]]]);

        self::assertIsArray($checked->blocks[0]['data']['items']);
        self::assertSame(['question' => 'A', 'answer' => '<p>Fine</p>'], $checked->blocks[0]['data']['items'][0]);
        self::assertSame(['/0/data/items/1/answer'], array_map(static fn ($issue): string => $issue->fieldPointer(), $checked->issues));
    }

    public function testSearchEnginesGetTheQuestionsOnceForThePage(): void
    {
        $context = new PlainBlockContext();
        self::assertSame(
            ['@type' => 'FAQPage', 'mainEntity' => [['@type' => 'Question', 'name' => 'Open?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Yes & daily. Even Sunday.']]]],
            new FaqBlock()->structuredData(['items' => [['question' => 'Open?', 'answer' => '<p>Yes &amp; <b>daily</b>.</p><p>Even Sunday.</p>'], ['question' => 'None', 'answer' => '']]], $context),
        );
        $fixture = new BlockFixture([new FaqBlock()]);
        $faq = static fn (string $question): array => ['type' => 'faq', 'version' => 1, 'data' => ['items' => [['question' => $question, 'answer' => '<p>Yes.</p>']]]];
        $column = ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [$faq('B?')]], ['blocks' => []]]]];
        $nodes = $fixture->renderer()->structuredData([$faq('A?'), $column, $faq('C?')], $fixture->context());

        self::assertCount(1, $nodes);
        self::assertIsArray($nodes[0]['mainEntity']);
        self::assertSame(['A?', 'B?', 'C?'], array_column($nodes[0]['mainEntity'], 'name'));
        self::assertSame([], $fixture->renderer()->structuredData([], $fixture->context()));
    }
}
