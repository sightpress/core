<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Tests\Support\Text;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

#[CoversClass(TableShape::class)]
#[UsesNamespace('SightPress\Core\Block')]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Tenant')]
final class TableShapeTest extends TestCase
{
    /**
     * @param int $columns
     * @param int $rows
     *
     * @return array<string, mixed>
     */
    private static function table(int $columns, int $rows): array
    {
        return [
            'caption' => 'Opening hours',
            'row_headings' => true,
            'columns' => array_fill(0, $columns, ['heading' => 'Day']),
            'rows' => array_fill(0, $rows, ['cells' => array_fill(0, $columns, ['html' => '<strong>9</strong>'])]),
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function schemaCases(): iterable
    {
        yield 'the example' => [[
            'caption' => 'Opening hours',
            'row_headings' => true,
            'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Closes', 'align' => 'end']],
            'rows' => [
                ['cells' => [['html' => 'Monday'], ['html' => '09:00'], ['html' => '17:00']]],
                ['cells' => [['html' => 'Sunday'], ['html' => '<strong>Closed</strong>'], []]],
            ],
        ], []];
        yield 'smallest' => [self::table(1, 1), []];
        yield 'largest' => [self::table(12, 100), []];
        yield 'unfinished: no caption or headings' => [['columns' => [[], []], 'rows' => [['cells' => [[], []]]]], []];
        yield 'no columns' => [self::table(0, 1), ['[columns]' => 'Add at least 1.']];
        yield 'thirteen columns' => [self::table(13, 1), ['[columns]' => 'Use at most 12.', '[rows][0][cells]' => 'Use at most 12.']];
        yield 'no rows' => [self::table(2, 0), ['[rows]' => 'Add at least 1.']];
        yield 'a hundred and one rows' => [self::table(2, 101), ['[rows]' => 'Use at most 100.']];
        yield 'start isn\'t stored' => [['columns' => [['align' => 'start']], 'rows' => [['cells' => [[]]]]], ['[columns][0][align]' => 'Choose one of the options.']];
        yield 'long cell' => [['columns' => [[]], 'rows' => [['cells' => [['html' => str_repeat('x', 2001)]]]]], ['[rows][0][cells][0][html]' => 'Use 2000 characters or fewer.']];
        yield 'long caption and heading' => [['caption' => str_repeat('x', 301), 'columns' => [['heading' => str_repeat('x', 201)]], 'rows' => [['cells' => [[]]]]], ['[caption]' => 'Use 300 characters or fewer.', '[columns][0][heading]' => 'Use 200 characters or fewer.']];
        yield 'other fields' => [['columns' => [['width' => 3]], 'rows' => [['cells' => [['text' => 'x']], 'id' => 1]]], ['[columns][0][width]' => 'This field isn\'t allowed here.', '[rows][0][cells][0][text]' => 'This field isn\'t allowed here.', '[rows][0][id]' => 'This field isn\'t allowed here.']];
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $expected
     */
    #[DataProvider('schemaCases')]
    public function testTheSchemaHoldsATable(array $data, array $expected): void
    {
        $violations = Validation::createValidator()->validate($data, SchemaConstraints::for(TableShape::schema(), 'table'));

        $found = [];
        foreach ($violations as $violation) {
            /** @var ConstraintViolationInterface $violation */
            $found[$violation->getPropertyPath()] = (string) $violation->getMessage();
        }
        self::assertSame($expected, Text::of($found));
    }

    public function testCellsAreInlineRichText(): void
    {
        $cell = TableShape::schema();
        foreach (['properties', 'rows', 'items', 'properties', 'cells', 'items', 'properties', 'html'] as $key) {
            self::assertIsArray($cell);
            self::assertArrayHasKey($key, $cell);
            $cell = $cell[$key];
        }
        self::assertIsArray($cell);
        self::assertSame(['text/html', 'inline', 2000], [$cell['contentMediaType'], $cell['format'], $cell['maxLength']]);
    }

    public function testEveryRowNeedsOneCellPerColumn(): void
    {
        self::assertSame([], TableShape::problems(self::table(3, 2)));
        self::assertSame([], TableShape::problems(['columns' => 'x', 'rows' => []]), 'left to the schema');

        $problems = TableShape::problems([
            'columns' => [[], [], []],
            'rows' => [['cells' => [[], [], []]], ['cells' => [[]]], ['cells' => [[], [], [], []]], ['other' => 1], 'x'],
        ]);

        self::assertSame([
            '/rows/1/cells' => 'Row 2 needs 3 cells, one for each column, but it has 1.',
            '/rows/2/cells' => 'Row 3 needs 3 cells, one for each column, but it has 4.',
            '/rows/3/cells' => 'Row 4 needs 3 cells, one for each column, but it has 0.',
            '/rows/4/cells' => 'Row 5 needs 3 cells, one for each column, but it has 0.',
        ], Text::of(array_map(strval(...), $problems)));
        self::assertSame(['/rows/0/cells' => 'Row 1 needs 1 cell, one for each column, but it has 2.'], Text::of(array_map(strval(...), TableShape::problems(['columns' => [[]], 'rows' => [['cells' => [[], []]]]]))));
    }

    public function testTheGridKeepsEveryCellInItsColumn(): void
    {
        self::assertSame(
            [
                ['Monday', null, '17:00'],
                [null, 'x', null],
                ['a', 'b', 'c'],
                [null, null, null],
            ],
            TableShape::grid([
                'columns' => [[], [], []],
                'rows' => [
                    ['cells' => [['html' => 'Monday'], [], ['html' => '17:00']]],
                    ['cells' => [['html' => ''], ['html' => 'x']]],
                    ['cells' => [['html' => 'a'], ['html' => 'b'], ['html' => 'c'], ['html' => 'd']]],
                    'not a row',
                ],
            ]),
        );
        self::assertSame([], TableShape::grid([]));
        self::assertSame([[]], TableShape::grid(['rows' => [['cells' => [['html' => 'x']]]]]), 'no columns, no cells');
        self::assertSame([[null]], TableShape::grid(['columns' => [[]], 'rows' => [['cells' => ['x']]]]));
    }

    public function testKnowsItsSchemaAndStartsATableWithTwoColumnsAndTwoRows(): void
    {
        self::assertTrue(TableShape::is(TableShape::schema()));
        self::assertFalse(TableShape::is(['type' => 'object', 'properties' => []]));
        self::assertSame(['columns' => [[], []], 'rows' => [['cells' => [[], []]], ['cells' => [[], []]]]], TableShape::blank());
        self::assertSame([], TableShape::problems(TableShape::blank()));
    }
}
