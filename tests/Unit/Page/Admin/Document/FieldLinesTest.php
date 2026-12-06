<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\FieldLine;
use SightPress\Core\Page\Admin\Document\FieldLines;
use SightPress\Core\Template\Message;

#[CoversClass(FieldLines::class)]
#[CoversClass(FieldLine::class)]
#[UsesNamespace('SightPress\Core')]
final class FieldLinesTest extends TestCase
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'text' => ['type' => 'string'],
            'on' => ['type' => 'boolean'],
            'count' => ['type' => 'integer'],
            'ratio' => ['type' => 'number'],
            'tone' => ['enum' => ['calm', 7]],
            'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'done' => ['type' => 'boolean'], 'more' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => []]]]]],
            'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['blocks' => ['type' => 'array', 'items' => ['type' => 'object']]]]],
        ],
    ];

    public function testWritesTheFieldsInTheSchemasOrder(): void
    {
        $lines = FieldLines::write(self::SCHEMA, ['tone' => 7, 'text' => "Two\nlines", 'on' => false, 'count' => 3, 'ratio' => 1.5, 'links' => [['url' => '/'], []], 'columns' => [[], []], 'stray' => 'x']);

        self::assertSame([
            ['text', "Two\nlines"], ['on', 'no'], ['count', '3'], ['ratio', '1.5'], ['tone', '7'], ['links.1.url', '/'], ['links.2', ''],
        ], array_map(static fn (FieldLine $line): array => [$line->name, $line->value], $lines));
        self::assertSame('', FieldLines::text(null));
        self::assertSame('yes', FieldLines::text(true));
    }

    public function testReadsTheFieldsBackAsTheBlockStoresThem(): void
    {
        [$data, $problems] = FieldLines::read(self::SCHEMA, [
            new FieldLine('links.2.url', '/b'),
            new FieldLine('tone', ' 7 '),
            new FieldLine('text', "Two\r\nlines"),
            new FieldLine('on', 'YES'),
            new FieldLine('count', ' -12 '),
            new FieldLine('ratio', '2'),
            new FieldLine('links.3', ''),
        ], new Message('block 1 (Note)'));

        self::assertSame([], $problems);
        self::assertSame(['text' => "Two\nlines", 'on' => true, 'count' => -12, 'ratio' => 2.0, 'tone' => 7, 'links' => [[], ['url' => '/b'], []]], $data);
        self::assertSame([[], []], FieldLines::read(self::SCHEMA, [new FieldLine('on', ' ')], new Message('b')), 'an empty box is left out');
        self::assertSame([['on' => false, 'links' => [[]]], []], FieldLines::read(self::SCHEMA, [new FieldLine('on', 'no'), new FieldLine('text', '  '), new FieldLine('count', ''), new FieldLine('links.1.url', '')], new Message('b')));
        self::assertSame([['count' => 'many', 'ratio' => 'half', 'tone' => 'loud'], []], FieldLines::read(self::SCHEMA, [new FieldLine('count', 'many'), new FieldLine('ratio', 'half'), new FieldLine('tone', 'loud')], new Message('b')), 'the block checks say what is wrong with them');
    }

    public function testSaysWhatCantBeRead(): void
    {
        [, $problems] = FieldLines::read(self::SCHEMA, [
            new FieldLine('text', 'a', 3),
            new FieldLine('text', 'b', 4),
            new FieldLine('colour', 'red', 5),
            new FieldLine('on', 'maybe', 6),
            new FieldLine('links.x.url', '/', 7),
            new FieldLine('links.1.size', '2', 8),
            new FieldLine('links.1.more', '2', 9),
            new FieldLine('links.2', 'text', 10),
            new FieldLine('links.1.url.extra', '/', 11),
            new FieldLine('text.1', 'a', 12),
            new FieldLine('links.1.on', 'x', 13),
            new FieldLine('links.1.done', 'x', 14),
        ], new Message('block 2 (Note)'));

        self::assertSame([
            'Line 4, block 2 (Note): The field “text” is written twice.',
            'Line 5, block 2 (Note): This block has no field called “colour”.',
            'Line 6, block 2 (Note): Write yes or no here, not “maybe”.',
            'Line 7, block 2 (Note): This block has no field called “links.x.url”.',
            'Line 8, block 2 (Note): This block has no field called “links.1.size”.',
            'Line 9, block 2 (Note): This block has no field called “links.1.more”.',
            'Line 10, block 2 (Note): “links.2” only marks an empty item and can’t have a value. Write its fields as “links.2.name: value”.',
            'Line 11, block 2 (Note): This block has no field called “links.1.url.extra”.',
            'Line 12, block 2 (Note): This block has no field called “text.1”.',
            'Line 13, block 2 (Note): This block has no field called “links.1.on”.',
            'Line 14, block 2 (Note): Write yes or no here, not “x”.',
        ], array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $problems));
    }

    public function testTellsWhetherDataFitsTheFields(): void
    {
        self::assertTrue(FieldLines::fits(self::SCHEMA, ['text' => 'a', 'links' => [['url' => '/']], 'columns' => [[]]]));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['stray' => 'a']));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['text' => ['a']]));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['links' => 'a']));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['links' => ['a' => ['url' => '/']]]));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['links' => ['a']]));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['links' => [['url' => ['/']]]]));
        self::assertFalse(FieldLines::fits(self::SCHEMA, ['links' => array_fill(0, FieldLines::MAX_ITEMS + 1, [])]));
    }
}
