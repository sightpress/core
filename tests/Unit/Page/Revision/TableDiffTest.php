<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Revision;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Revision\DiffRow;
use SightPress\Core\Page\Revision\TableDiff;
use SightPress\Core\Tests\Support\Text;

#[CoversClass(TableDiff::class)]
#[UsesNamespace('SightPress\Core')]
final class TableDiffTest extends TestCase
{
    private const array HOURS = [
        'caption' => 'Opening hours',
        'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end']],
        'rows' => [
            ['cells' => [['html' => 'Monday'], ['html' => '09:00']]],
            ['cells' => [['html' => 'Tuesday'], ['html' => '09:00']]],
            ['cells' => [['html' => 'Sunday'], []]],
        ],
    ];

    public function testARowAddedAtTheTopIsOneAddedRow(): void
    {
        $new = self::HOURS;
        array_unshift($new['rows'], ['cells' => [['html' => 'Holidays'], ['html' => '<strong>Closed</strong>']]]);

        self::assertSame([['Row 1', 'added', [['added', 'Holidays | Closed']]]], self::rows(TableDiff::compare(self::HOURS, $new)));
        self::assertSame([], TableDiff::compare(self::HOURS, self::HOURS));
    }

    public function testRowsAreRemovedMovedOrChangedCellByCell(): void
    {
        $new = self::HOURS;
        $new['rows'] = [
            ['cells' => [['html' => 'Sunday'], []]],
            ['cells' => [['html' => 'Monday'], ['html' => '10:00']]],
        ];

        // Sunday stays where it is; Monday moved above it and changed; Tuesday is gone.
        self::assertSame([
            ['Row 2 before', 'removed', [['removed', 'Tuesday | 09:00']]],
            ['Row 2', 'moved', [['same', 'Moved here from row 1.']]],
            ['Row 2, Opens', 'changed', [['removed', '09:00'], ['added', '10:00']]],
        ], self::rows(TableDiff::compare(self::HOURS, $new)));

        $cells = self::HOURS;
        $cells['rows'][2]['cells'][1] = ['html' => 'Closed'];
        $cells['rows'][1]['cells'][1] = [];
        self::assertSame([
            ['Row 2, Opens', 'removed', [['removed', '09:00']]],
            ['Row 3, Opens', 'added', [['added', 'Closed']]],
        ], self::rows(TableDiff::compare(self::HOURS, $cells)));
    }

    public function testColumnsArePairedByHeadingSoRowsStayPaired(): void
    {
        $new = self::HOURS;
        $new['columns'] = [['heading' => 'Day'], ['heading' => 'Notes'], ['heading' => 'Opens', 'align' => 'center']];
        $new['rows'] = array_map(static fn (array $row): array => ['cells' => [$row['cells'][0], [], $row['cells'][1]]], self::HOURS['rows']);
        $new['rows'][0]['cells'][1] = ['html' => 'Busy'];

        self::assertSame([
            ['Column 2', 'added', [['added', 'Notes']]],
            ['Column 3 › Line up the text', 'changed', [['removed', 'At the end of the line'], ['added', 'Centre']]],
            ['Row 1, Notes', 'added', [['added', 'Busy']]],
        ], self::rows(TableDiff::compare(self::HOURS, $new)));

        $renamed = self::HOURS;
        $renamed['columns'] = [['heading' => 'Weekday'], ['heading' => 'Opens']];
        self::assertSame([
            ['Column 1 › Column heading', 'changed', [['removed', 'Day'], ['added', 'Weekday']]],
            ['Column 2 › Line up the text', 'changed', [['removed', 'At the end of the line'], ['added', 'At the start']]],
        ], self::rows(TableDiff::compare(self::HOURS, $renamed)));

        $moved = self::HOURS;
        $moved['columns'] = array_reverse(self::HOURS['columns']);
        $moved['rows'] = array_map(static fn (array $row): array => ['cells' => array_reverse(array_pad($row['cells'], 2, []))], self::HOURS['rows']);
        self::assertSame([['Column 2', 'moved', [['same', 'Moved here from column 1.']]]], self::rows(TableDiff::compare(self::HOURS, $moved)));

        $gone = ['columns' => [['heading' => 'Opens', 'align' => 'end']], 'rows' => [['cells' => [['html' => '09:00']]], ['cells' => [['html' => '09:00']]], ['cells' => [[]]]]];
        self::assertSame([
            ['Column 1 before', 'removed', [['removed', 'Day']]],
            ['Row 1, Day', 'removed', [['removed', 'Monday']]],
            ['Row 2, Day', 'removed', [['removed', 'Tuesday']]],
            ['Row 3, Day', 'removed', [['removed', 'Sunday']]],
        ], self::rows(TableDiff::compare(self::HOURS, $gone)));
    }

    public function testANewOrRemovedTableListsEverything(): void
    {
        $table = ['columns' => [[], ['heading' => 'B']], 'rows' => [['cells' => [[], []]], 'odd']];

        self::assertSame([
            ['Column 1', 'added', [['added', 'No heading']]],
            ['Column 2', 'added', [['added', 'B']]],
            ['Row 1', 'added', [['added', 'An empty row']]],
            ['Row 2', 'added', [['added', 'An empty row']]],
        ], self::rows(TableDiff::compare([], $table)));
        self::assertSame([
            ['Column 1 before', 'removed', [['removed', 'No heading']]],
            ['Column 2 before', 'removed', [['removed', 'B']]],
            ['Row 1 before', 'removed', [['removed', 'An empty row']]],
            ['Row 2 before', 'removed', [['removed', 'An empty row']]],
        ], self::rows(TableDiff::compare($table, ['columns' => 'x'])));

        $named = ['columns' => [[], ['heading' => 'B']], 'rows' => [['cells' => [['html' => 'x'], []]]]];
        self::assertSame([['Row 1, column 1', 'changed', [['removed', 'x'], ['added', 'y']]]], self::rows(TableDiff::compare($named, ['rows' => [['cells' => [['html' => 'y'], []]]]] + $named)));
    }

    /**
     * @param list<DiffRow> $rows
     *
     * @return list<array{string, string, list<array{string, mixed}>}>
     */
    private static function rows(array $rows): array
    {
        return array_map(static fn (DiffRow $row): array => [
            implode(' › ', array_map(static fn ($part): string => $part->text === '' ? '' : (is_string($text = Text::of($part)) ? $text : ''), $row->label)),
            $row->status,
            array_map(static fn (array $part): array => [$part[0], Text::of($part[1])], $row->parts),
        ], $rows);
    }
}
