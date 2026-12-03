<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Editor;

use SightPress\Core\Tests\Support\Text;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\GalleryBlock;
use SightPress\Core\Page\Admin\Editor\BlockOperation;
use SightPress\Core\Page\Admin\Editor\OperationResult;
use SightPress\Core\Page\Admin\Editor\TableConfirmation;
use SightPress\Core\Tests\Support\GridBlockType;
use SightPress\Core\Tests\Support\BlockFixture;

#[CoversClass(BlockOperation::class)]
#[CoversClass(OperationResult::class)]
#[CoversClass(TableConfirmation::class)]
#[UsesNamespace('SightPress\Core')]
final class BlockOperationTest extends TestCase
{
    private const string SAVE = ' Save the page to keep this change.';

    private BlockOperation $operations;

    /** @var list<array{type: string, version: int, data: array<string, mixed>}> */
    private array $blocks;

    protected function setUp(): void
    {
        $this->operations = new BlockOperation(new BlockFixture([new GalleryBlock()])->types);
        $this->blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'One', 'level' => 2]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Two</p>']],
            ['type' => 'gallery', 'version' => 1, 'data' => ['images' => [['media' => 1], ['media' => 2]]]],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => []], ['blocks' => []]]]],
            ['type' => 'gone.block', 'version' => 1, 'data' => []],
        ];
    }

    public function testAddsABlockOfTheChosenTypeAtTheEnd(): void
    {
        $result = $this->operations->apply('en-GB', $this->blocks, 'add:/blocks', 'heading');

        self::assertNotNull($result);
        self::assertCount(6, $result->blocks);
        self::assertSame(['type' => 'heading', 'version' => 1, 'data' => []], Text::of($result->blocks[5]));
        self::assertSame('Added a Heading block. It is block 6 of 6.' . self::SAVE, Text::of($result->message));
        self::assertSame('en-gb-blocks-5', Text::of($result->focus));
        self::assertNull($this->operations->apply('en-GB', $this->blocks, 'add:/blocks', 'no_such_type'));
        self::assertNull($this->operations->apply('en-GB', $this->blocks, 'add:/blocks'));
    }

    public function testAddsPicturesColumnsAndBlocksInsideColumns(): void
    {
        $picture = $this->operations->apply('en-GB', $this->blocks, 'add:/blocks/2/data/images');
        self::assertNotNull($picture);
        self::assertSame([['media' => 1], ['media' => 2], []], Text::of($picture->blocks[2]['data']['images']));
        self::assertSame('Added picture 3 of 3.' . self::SAVE, Text::of($picture->message));
        self::assertSame('en-gb-blocks-2-data-images-2', Text::of($picture->focus));

        $column = $this->operations->apply('en-GB', $this->blocks, 'add:/blocks/3/data/columns');
        self::assertNotNull($column);
        self::assertSame([["blocks" => []], ["blocks" => []], []], Text::of($column->blocks[3]['data']['columns']));
        self::assertSame('Added column 3 of 3.' . self::SAVE, Text::of($column->message));

        $inside = $this->operations->apply('en-GB', $this->blocks, 'add:/blocks/3/data/columns/1/blocks', 'rich_text');
        self::assertNotNull($inside);
        self::assertSame([['blocks' => []], ['blocks' => [['type' => 'rich_text', 'version' => 1, 'data' => []]]]], Text::of($inside->blocks[3]['data']['columns']));
        self::assertSame('en-gb-blocks-3-data-columns-1-blocks-0', Text::of($inside->focus));
    }

    public function testMovesUpAndDownWithFocusOnTheSameButtonWhileItIsThere(): void
    {
        $up = $this->operations->apply('en-GB', $this->blocks, 'up:/blocks/2');
        self::assertNotNull($up);
        self::assertSame(['gallery', 'rich_text'], Text::of([$up->blocks[1]['type'], $up->blocks[2]['type']]));
        self::assertSame('Moved block 3 (Gallery) up. It is now block 2 of 5.' . self::SAVE, Text::of($up->message));
        self::assertSame('en-gb-blocks-1-up', Text::of($up->focus));

        $top = $this->operations->apply('en-GB', $this->blocks, 'up:/blocks/1');
        self::assertSame('en-gb-blocks-0-down', Text::of($top?->focus), 'first now: focus moves to "Move down"');

        $down = $this->operations->apply('en-GB', $this->blocks, 'down:/blocks/0');
        self::assertSame('en-gb-blocks-1-down', Text::of($down?->focus));
        $bottom = $this->operations->apply('en-GB', $this->blocks, 'down:/blocks/3');
        self::assertNotNull($bottom);
        self::assertSame('en-gb-blocks-4-up', Text::of($bottom->focus), 'last now: focus moves to "Move up"');
        self::assertSame('Moved block 4 (Columns) down. It is now block 5 of 5.' . self::SAVE, Text::of($bottom->message));

        $picture = $this->operations->apply('en-GB', $this->blocks, 'down:/blocks/2/data/images/0');
        self::assertNotNull($picture);
        self::assertSame([['media' => 2], ['media' => 1]], Text::of($picture->blocks[2]['data']['images']));
        self::assertSame('Moved picture 1 down. It is now picture 2 of 2.' . self::SAVE, Text::of($picture->message));
    }

    public function testRemovesWithFocusOnTheList(): void
    {
        $removed = $this->operations->apply('en-GB', $this->blocks, 'remove:/blocks/4');

        self::assertNotNull($removed);
        self::assertCount(4, $removed->blocks);
        self::assertSame('Removed block 5 (unknown).' . self::SAVE, Text::of($removed->message));
        self::assertSame('en-gb-blocks', Text::of($removed->focus));
    }

    public function testIgnoresButtonsThatDontMatchTheBlocks(): void
    {
        foreach ([
            'jump:/blocks/0', 'up:/blocks/0', 'down:/blocks/4', 'up:/blocks/9', 'up:/blocks/x', 'up:/other/0',
            'add:/other', 'add:/blocks/9/data/columns', 'add:/blocks/0/data/text', 'add:/blocks/0/x/y', 'add:/blocks/0/data',
            'add:/blocks/0/data/nothing', 'add:/blocks/4/data/x', 'remove:/blocks', 'up',
        ] as $op) {
            self::assertNull($this->operations->apply('en-GB', $this->blocks, $op, 'heading'), $op);
        }
    }

    /**
     * @return list<array{type: string, version: int, data: array<string, mixed>}>
     */
    private static function table(string $first = 'Monday'): array
    {
        return [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Hours', 'level' => 2]],
            ['type' => 'acme.grid', 'version' => 1, 'data' => [
                'caption' => 'Opening hours',
                'columns' => [['heading' => 'Day'], ['heading' => 'Opens'], []],
                'rows' => [['cells' => [['html' => $first], ['html' => '09:00'], []]], ['cells' => [[], [], []]], ['cells' => [['html' => 'Sunday'], [], []]]],
            ]],
        ];
    }

    private function grid(): BlockOperation
    {
        return new BlockOperation(new BlockFixture([new GridBlockType()])->types);
    }

    public function testAddsRowsAndColumnsToATable(): void
    {
        $row = $this->grid()->apply('en-GB', self::table(), 'row-add:/blocks/1/data/rows');
        self::assertNotNull($row);
        self::assertSame(['cells' => [[], [], []]], self::at($row->blocks, 1, 'data', 'rows', 3));
        self::assertSame('Opening hours', self::at($row->blocks, 1, 'data', 'caption'));
        self::assertSame(['Added row 4 of 4.' . self::SAVE, 'en-gb-blocks-1-data-rows-3-cells-0-html'], Text::of([$row->message, $row->focus]));

        $column = $this->grid()->apply('en-GB', self::table(), 'column-add:/blocks/1/data/columns');
        self::assertNotNull($column);
        self::assertCount(4, (array) self::at($column->blocks, 1, 'data', 'columns'));
        self::assertSame([4, 4, 4], array_map(static fn (mixed $cells): int => is_array($cells) ? count($cells) : 0, array_column((array) self::at($column->blocks, 1, 'data', 'rows'), 'cells')));
        self::assertSame(['Added column 4 of 4.' . self::SAVE, 'en-gb-blocks-1-data-columns-3'], Text::of([$column->message, $column->focus]));

        $full = [['type' => 'acme.grid', 'version' => 1, 'data' => ['columns' => array_fill(0, 12, []), 'rows' => array_fill(0, 100, ['cells' => array_fill(0, 12, [])])]]];
        self::assertNull($this->grid()->apply('en-GB', $full, 'row-add:/blocks/0/data/rows'));
        self::assertNull($this->grid()->apply('en-GB', $full, 'column-add:/blocks/0/data/columns'));
    }

    public function testMovesRowsAndColumnsAndSaysWhereFocusGoes(): void
    {
        $up = $this->grid()->apply('en-GB', self::table(), 'row-up:/blocks/1/data/rows/2');
        self::assertNotNull($up);
        self::assertSame('Sunday', self::at($up->blocks, 1, 'data', 'rows', 1, 'cells', 0, 'html'));
        self::assertSame(['Moved row 3 up. It is now row 2 of 3.' . self::SAVE, 'en-gb-blocks-1-data-rows-1-up'], Text::of([$up->message, $up->focus]));
        $down = $this->grid()->apply('en-GB', self::table(), 'row-down:/blocks/1/data/rows/1');
        self::assertSame(['Moved row 2 down. It is now row 3 of 3.' . self::SAVE, 'en-gb-blocks-1-data-rows-2-up'], Text::of([$down?->message, $down?->focus]));

        $right = $this->grid()->apply('en-GB', self::table(), 'column-right:/blocks/1/data/columns/1');
        self::assertNotNull($right);
        self::assertSame([[], ['heading' => 'Opens']], array_slice((array) self::at($right->blocks, 1, 'data', 'columns'), 1));
        self::assertSame([[], ['html' => '09:00']], array_slice((array) self::at($right->blocks, 1, 'data', 'rows', 0, 'cells'), 1));
        self::assertSame(['Moved column Opens right. It is now column 3 of 3.' . self::SAVE, 'en-gb-blocks-1-data-columns-2-left'], Text::of([$right->message, $right->focus]));
        $left = $this->grid()->apply('en-GB', self::table(), 'column-left:/blocks/1/data/columns/2');
        self::assertSame(['Moved column 3 left. It is now column 2 of 3.' . self::SAVE, 'en-gb-blocks-1-data-columns-1-left'], Text::of([$left?->message, $left?->focus]));

        self::assertNull($this->grid()->apply('en-GB', self::table(), 'row-up:/blocks/1/data/rows/0'));
        self::assertNull($this->grid()->apply('en-GB', self::table(), 'column-right:/blocks/1/data/columns/2'));
    }

    public function testAsksBeforeRemovingARowOrColumnWithText(): void
    {
        $empty = $this->grid()->apply('en-GB', self::table(), 'row-remove:/blocks/1/data/rows/1');
        self::assertNotNull($empty);
        self::assertNull($empty->confirm);
        self::assertCount(2, (array) self::at($empty->blocks, 1, 'data', 'rows'));
        self::assertSame(['Removed row 2. The table has 2 rows now.' . self::SAVE, 'en-gb-blocks-1-data-rows'], Text::of([$empty->message, $empty->focus]));

        $asked = $this->grid()->apply('en-GB', self::table(), 'column-remove:/blocks/1/data/columns/1');
        self::assertNotNull($asked);
        self::assertSame(self::table(), $asked->blocks, 'nothing changes yet');
        $confirm = $asked->confirm;
        self::assertNotNull($confirm);
        self::assertSame(['/blocks/1/data/rows', 'en-gb-blocks-1-data-rows-confirm', 'column-remove-confirmed:/blocks/1/data/columns/1', 'keep-column:/blocks/1/data/columns/1'], [$confirm->table, $confirm->id, $confirm->remove, $confirm->keep]);
        self::assertSame(['There is text in column Opens: “Opens, 09:00”. Remove it, with its cell in every row?', 'Remove column Opens', 'Keep column Opens', 'en-gb-blocks-1-data-rows-confirm'], Text::of([$confirm->question, $confirm->removeLabel, $confirm->keepLabel, $asked->focus]));
        self::assertSame('There is text in column Opens: “Opens, 09:00”. Remove it, with its cell in every row?', Text::of($asked->message));

        $removed = $this->grid()->apply('en-GB', self::table(), $confirm->remove);
        self::assertNotNull($removed);
        self::assertSame([['heading' => 'Day'], []], self::at($removed->blocks, 1, 'data', 'columns'));
        self::assertSame([['html' => 'Monday'], []], self::at($removed->blocks, 1, 'data', 'rows', 0, 'cells'));
        self::assertSame('Removed column Opens. The table has 2 columns now.' . self::SAVE, Text::of($removed->message));

        $kept = $this->grid()->apply('en-GB', self::table(), $confirm->keep);
        self::assertSame(['Kept column Opens.' . self::SAVE, 'en-gb-blocks-1-data-columns-1-remove'], Text::of([$kept?->message, $kept?->focus]));
        self::assertSame(self::table(), $kept?->blocks);

        $long = self::table(str_repeat('word ', 30));
        $row = $this->grid()->apply('en-GB', $long, 'row-remove:/blocks/1/data/rows/0')?->confirm;
        self::assertSame('There is text in row 1: “' . rtrim(str_repeat('word ', 16)) . '…”. Remove it?', Text::of($row?->question));
        self::assertSame('keep-row:/blocks/1/data/rows/0', $row?->keep);
        self::assertSame('Kept row 1.' . self::SAVE, Text::of($this->grid()->apply('en-GB', $long, 'keep-row:/blocks/1/data/rows/0')?->message));
    }

    public function testRefusesTableButtonsThatDoNotMatchATable(): void
    {
        $one = [self::table()[0], ['type' => 'acme.grid', 'version' => 1, 'data' => ['columns' => [['heading' => 'A']], 'rows' => [['cells' => [['html' => 'x']]]]]]];
        foreach ([
            [$one, 'row-remove:/blocks/1/data/rows/0'],
            [$one, 'column-remove-confirmed:/blocks/1/data/columns/0'],
            [self::table(), 'row-up:/blocks/1/data/rows/9'],
            [self::table(), 'row-up:/blocks/1/data/rows/x'],
            [self::table(), 'row-up:/blocks/1/data/columns/1'],
            [self::table(), 'row-add:/blocks/1/data/columns'],
            [self::table(), 'row-add:/blocks/1/rows'],
            [self::table(), 'row-add:/blocks/0/data/rows'],
            [self::table(), 'row-add:/blocks/7/data/rows'],
            [[['type' => 'acme.grid', 'version' => 1, 'data' => 'odd']], 'row-add:/blocks/0/data/rows'],
            [[['type' => 'acme.grid', 'version' => 1, 'data' => ['columns' => 'x', 'rows' => 'y']]], 'row-up:/blocks/0/data/rows/0'],
        ] as [$blocks, $op]) {
            /** @var list<array{type: string, version: int, data: array<string, mixed>}> $blocks */
            self::assertNull($this->grid()->apply('en-GB', $blocks, $op), $op);
        }
    }

    private static function at(mixed $tree, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($tree);
            $tree = $tree[$key] ?? null;
        }

        return $tree;
    }
}
