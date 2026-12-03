<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\TableEdit;

#[CoversClass(TableEdit::class)]
final class TableEditTest extends TestCase
{
    private const array TABLE = [
        'caption' => 'Opening hours',
        'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end']],
        'rows' => [
            ['cells' => [['html' => 'Monday'], ['html' => '09:00']]],
            ['cells' => [['html' => 'Sunday']]],
        ],
    ];

    public function testAddsMovesAndRemovesRows(): void
    {
        $added = TableEdit::addRow(self::TABLE);
        self::assertSame([
            ['cells' => [['html' => 'Monday'], ['html' => '09:00']]],
            ['cells' => [['html' => 'Sunday'], []]],
            ['cells' => [[], []]],
        ], $added['rows']);
        self::assertSame('Opening hours', $added['caption']);

        self::assertSame([['cells' => [['html' => 'Sunday']]], ['cells' => [['html' => 'Monday'], ['html' => '09:00']]]], TableEdit::moveRow(self::TABLE, 1, 0)['rows']);
        self::assertSame(self::TABLE['rows'], TableEdit::moveRow(self::TABLE, 1, 2)['rows']);
        self::assertSame([['cells' => [['html' => 'Sunday']]]], TableEdit::removeRow(self::TABLE, 0)['rows']);
        self::assertSame(self::TABLE['rows'], TableEdit::removeRow(self::TABLE, 5)['rows']);
    }

    public function testAColumnChangesTheHeadingAndEveryRowTogether(): void
    {
        $added = TableEdit::addColumn(self::TABLE);
        self::assertSame([['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], []], $added['columns']);
        self::assertSame([[['html' => 'Monday'], ['html' => '09:00'], []], [['html' => 'Sunday'], [], []]], array_column((array) $added['rows'], 'cells'));

        $moved = TableEdit::moveColumn(self::TABLE, 0, 1);
        self::assertSame([['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Day']], $moved['columns']);
        self::assertSame([[['html' => '09:00'], ['html' => 'Monday']], [[], ['html' => 'Sunday']]], array_column((array) $moved['rows'], 'cells'));

        $removed = TableEdit::removeColumn(self::TABLE, 0);
        self::assertSame([['heading' => 'Opens', 'align' => 'end']], $removed['columns']);
        self::assertSame([[['html' => '09:00']], [[]]], array_column((array) $removed['rows'], 'cells'));

        // A row longer than the columns loses the cells the table never shows.
        $long = ['columns' => [['heading' => 'A']], 'rows' => [['cells' => [['html' => '1'], ['html' => 'x']]], 'odd', ['cells' => 'odd']]];
        self::assertSame([[['html' => '1'], []], [[], []], [[], []]], array_column((array) TableEdit::addColumn($long)['rows'], 'cells'));
        self::assertSame([], TableEdit::addColumn([])['rows']);
    }

    public function testSaysWhatTextARowOrColumnHas(): void
    {
        self::assertSame('Monday, 09:00', TableEdit::rowText(self::TABLE, 0));
        self::assertSame('', TableEdit::rowText(['rows' => [['cells' => [['html' => '<strong> </strong>'], []]]]], 0));
        self::assertSame('', TableEdit::rowText(self::TABLE, 9));
        self::assertSame('Opens, 09:00', TableEdit::columnText(self::TABLE, 1));
        self::assertSame('Line one line two &', TableEdit::columnText(['columns' => [[]], 'rows' => [['cells' => [['html' => 'Line one<br>line  two &amp;']]]]], 0));
        self::assertSame('', TableEdit::columnText(['columns' => [[]], 'rows' => [['cells' => [[]]]]], 0));
    }
}
