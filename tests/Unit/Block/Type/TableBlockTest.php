<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Rule\TableRule;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Block\Type\TableBlock;
use SightPress\Core\Page\SearchText;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;
use Symfony\Component\Translation\Translator;

#[CoversClass(TableBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class TableBlockTest extends TestCase
{
    private const array HOURS = [
        'caption' => 'Opening hours',
        'row_headings' => true,
        'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Note', 'align' => 'center']],
        'rows' => [
            ['cells' => [['html' => 'Monday'], ['html' => '09:00'], ['html' => '<strong>Late</strong> | busy']]],
            ['cells' => [['html' => 'Sunday'], []]],
        ],
    ];

    public function testDescribesItself(): void
    {
        $type = self::type();

        self::assertSame(['table', 'Table', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(TableShape::schema(), $type->schema());
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([['plain', 'striped', 'compact'], ['width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData(self::HOURS, new PlainBlockContext()));
        self::assertEquals([new TableRule()], $type->a11yRules());
        self::assertSame([], $type->shapeProblems(['rows' => []] + self::HOURS));
        self::assertSame(['/rows/1/cells'], array_keys($type->shapeProblems(self::HOURS)));
    }

    public function testRendersARealTableInARegionNamedByItsCaption(): void
    {
        $html = self::type()->render(self::HOURS, new BlockFixture()->context());

        self::assertSame(
            '<div class="block-table" role="region" tabindex="0" aria-labelledby="table-1-caption"><table><caption id="table-1-caption">Opening hours</caption>'
            . '<thead><tr><th scope="col">Day</th><th scope="col" class="block-table__cell--end">Opens</th><th scope="col" class="block-table__cell--center">Note</th></tr></thead>'
            . '<tbody><tr><th scope="row">Monday</th><td class="block-table__cell--end">09:00</td><td class="block-table__cell--center"><strong>Late</strong> | busy</td></tr>'
            . '<tr><th scope="row">Sunday</th><td class="block-table__cell--end"></td><td class="block-table__cell--center"></td></tr></tbody></table></div>',
            $html,
        );
    }

    public function testEveryTableOfAPageHasItsOwnCaptionId(): void
    {
        $fixture = new BlockFixture([self::type()]);
        $table = ['type' => 'table', 'version' => 1, 'data' => self::HOURS];
        $html = $fixture->renderer()->html([$table, $table, ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [$table]], ['blocks' => []]]]]], $fixture->context());

        preg_match_all('/<caption id="([^"]+)"/', $html, $ids);
        self::assertSame(['table-1-caption', 'table-2-caption', 'table-3-caption'], $ids[1]);
        self::assertSame(3, substr_count($html, 'aria-labelledby="table-'));

        // Elsewhere (a module's own context) the id comes from the table itself.
        self::assertMatchesRegularExpression('/^<div class="block-table" role="region" tabindex="0" aria-labelledby="table-[0-9a-f]{8}-caption"><table><caption id="table-[0-9a-f]{8}-caption">/', self::type()->render(self::HOURS, new PlainBlockContext()));
    }

    public function testATableWithoutACaptionStillHasANamedRegion(): void
    {
        $type = self::type();
        $data = ['columns' => [['heading' => 'A'], ['heading' => 'B']], 'rows' => [['cells' => [['html' => '1'], ['html' => '2'], ['html' => 'extra']]]]];

        self::assertSame(
            '<div class="block-table" role="region" tabindex="0" aria-label="Table"><table><thead><tr><th scope="col">A</th><th scope="col">B</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table></div>',
            $type->render($data, new PlainBlockContext()),
        );
        self::assertSame('', $type->render(['columns' => [], 'rows' => []], new PlainBlockContext()));
        self::assertSame('', $type->renderMarkdown(['columns' => [], 'rows' => []], new PlainBlockContext()));
    }

    public function testMarkdownIsTheCaptionThenAPipeTable(): void
    {
        $type = self::type();
        $data = self::HOURS;
        $data['rows'][0]['cells'][0]['html'] = 'Mon<br>day <a href="/hours">hours</a> *';

        $markdown = $type->renderMarkdown($data, new BlockFixture()->context());

        self::assertSame(
            "Opening hours\n\n| Day | Opens | Note |\n| --- | ---: | :---: |\n| Mon<br>day [hours](https://demo.example/hours) \\* | 09:00 | **Late** \\| busy |\n| Sunday |  |  |",
            $markdown,
        );
        self::assertSame('Opening hours Day Opens Note Mon day hours * 09:00 Late | busy Sunday', SearchText::fromMarkdown($markdown));

        // In a right-to-left language, the start of a line is on the right.
        self::assertStringContainsString("\n| ---: | :--- | :---: |\n", $type->renderMarkdown(['caption' => 'שעות'] + self::HOURS, new BlockFixture()->contexts(PageFixture::site(['en-GB', 'he']))->create('he', 'https://demo.example')));
        self::assertStringStartsWith("| A |\n| --- |\n|  |", $type->renderMarkdown(['columns' => [['heading' => 'A']], 'rows' => [['cells' => [[]]]]], new PlainBlockContext()));
    }

    public function testCellsAreCleanedAndUnevenRowsRefusedOnSave(): void
    {
        $validator = new BlockFixture([self::type()])->validator();
        $saved = $validator->validate([['type' => 'table', 'version' => 1, 'data' => [
            'caption' => 'Prices',
            'columns' => [['heading' => 'Ticket'], ['heading' => 'Price']],
            'rows' => [['cells' => [['html' => '<p>Adult</p><script>alert(1)</script>'], ['html' => '<td>£4</td><img src="x.png" alt="">']]]],
        ]]]);

        self::assertSame([['Adult', '£4']], TableShape::grid($saved->blocks[0]['data']));

        $this->expectException(InvalidBlocks::class);
        $this->expectExceptionMessage('/0/data/rows/0/cells');
        $validator->validate([['type' => 'table', 'version' => 1, 'data' => ['columns' => [['heading' => 'A'], ['heading' => 'B']], 'rows' => [['cells' => [['html' => 'only one']]]]]]]);
    }

    private static function type(): TableBlock
    {
        return new TableBlock(new Translations(new Translator('en-GB')));
    }
}
