<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\TableShape;
use SightPress\Core\Page\Admin\Document\BlockPlaces;

#[CoversClass(BlockPlaces::class)]
#[UsesNamespace('SightPress\Core')]
final class BlockPlacesTest extends TestCase
{
    private const array BLOCKS = ['type' => 'array', 'items' => ['type' => 'object']];

    public function testTellsWhichSchemasCanBeWrittenAsFields(): void
    {
        self::assertTrue(BlockPlaces::writable(TableShape::schema()));
        self::assertTrue(BlockPlaces::writable(self::schema(['text' => ['type' => 'string'], 'blocks' => self::BLOCKS])));
        self::assertTrue(BlockPlaces::writable(self::schema(['tone' => ['enum' => ['a', 'b']]])));
        self::assertFalse(BlockPlaces::writable([]), 'no schema');
        self::assertFalse(BlockPlaces::writable(['type' => 'object']), 'no properties');
        self::assertFalse(BlockPlaces::writable(self::schema(['group' => ['type' => 'object', 'properties' => []]])), 'a group of fields');
        self::assertFalse(BlockPlaces::writable(self::schema(['list' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['inner' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]]]]]])), 'a list in a list');
        self::assertFalse(BlockPlaces::isScalar(['type' => 'array']));
        self::assertTrue(BlockPlaces::holdsBlocks(self::schema(['blocks' => self::BLOCKS])));
        self::assertTrue(BlockPlaces::holdsBlocks(self::schema(['columns' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['blocks' => self::BLOCKS]]]])));
        self::assertFalse(BlockPlaces::holdsBlocks(self::schema(['links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string']]]], 'text' => ['type' => 'string']])));
        self::assertSame([], BlockPlaces::items(['type' => 'array']));
    }

    public function testTakesBlocksOutOfTheirPlacesAndPutsThemBack(): void
    {
        $schema = self::schema([
            'title' => ['type' => 'string'],
            'blocks' => self::BLOCKS,
            'tabs' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'main' => self::BLOCKS, 'aside' => self::BLOCKS]]],
            'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['blocks' => self::BLOCKS]]],
            'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string']]]],
        ]);
        $data = [
            'title' => 'T',
            'blocks' => [['type' => 'a']],
            'tabs' => [['label' => 'One', 'main' => [['type' => 'b']]], 'odd'],
            'columns' => [['blocks' => [['type' => 'c']]]],
            'links' => [['url' => '/']],
        ];

        [$own, $places] = BlockPlaces::split($schema, $data);

        self::assertSame(['title' => 'T', 'tabs' => [['label' => 'One'], []], 'columns' => [[]], 'links' => [['url' => '/']]], $own);
        self::assertSame([
            'blocks' => [['type' => 'a']],
            'tabs.1.main' => [['type' => 'b']],
            'tabs.1.aside' => [],
            'tabs.2.main' => [],
            'tabs.2.aside' => [],
            'columns.1' => [['type' => 'c']],
        ], $places);
        self::assertSame(['title' => 'T', 'tabs' => [['label' => 'One', 'main' => [['type' => 'b']], 'aside' => []], ['main' => [], 'aside' => []]], 'columns' => [['blocks' => [['type' => 'c']]]], 'links' => [['url' => '/']], 'blocks' => [['type' => 'a']]], BlockPlaces::join($schema, $own, $places));
        self::assertSame(['columns' => [['blocks' => []], ['blocks' => []], ['blocks' => [['type' => 'd']]]]], BlockPlaces::join($schema, [], ['columns.3' => [['type' => 'd']], 'nowhere' => []]), 'items a place names are added');
    }

    public function testReadsPlaceKeys(): void
    {
        $schema = self::schema([
            'blocks' => self::BLOCKS,
            'tabs' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['main' => self::BLOCKS, 'aside' => self::BLOCKS]]],
            'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['blocks' => self::BLOCKS]]],
            'title' => ['type' => 'string'],
        ]);

        self::assertSame(['blocks', null, null], BlockPlaces::parse($schema, 'blocks'));
        self::assertSame(['columns', 2, 'blocks'], BlockPlaces::parse($schema, 'columns.2'));
        self::assertSame(['columns', 2, 'blocks'], BlockPlaces::parse($schema, 'columns.2.blocks'), 'the list may be named');
        self::assertSame(['tabs', 1, 'aside'], BlockPlaces::parse($schema, 'tabs.1.aside'));
        foreach (['tabs.1', 'tabs.1.other', 'blocks.1', 'columns', 'columns.0', 'title', 'missing', 'Columns.1', 'columns.1000'] as $key) {
            self::assertNull(BlockPlaces::parse($schema, $key), $key);
        }
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties];
    }
}
