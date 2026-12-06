<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\Assembly;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentAssembler;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\DocumentText;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\ControlKind;

/**
 * The round-trip properties every page editor codec must have (page-editors.md, *The hard parts* 1; ADR-0095), run on
 * every fixture page ({@see DocumentFixtures}): opening and saving gives exactly the same blocks; changing one block
 * leaves every other block exactly as it was; reordering blocks, at the top and inside columns, gives the same blocks in
 * the new order; and a ref used twice, a ref that isn't on the page or an unknown type saves nothing. Each codec's test
 * extends this and adds the cases of its own notation.
 */
abstract class DocumentCodecTestCase extends TestCase
{
    protected BlockTypeCatalogue $types;

    protected DocumentCodec $codec;

    protected function setUp(): void
    {
        $this->types = CoreBlockTypes::catalogue();
        $this->codec = $this->codec($this->types);
    }

    abstract protected function codec(BlockTypeCatalogue $types): DocumentCodec;

    /**
     * A document with one block marker that can't be read (a typing mistake), around some text.
     */
    abstract protected function brokenMarker(): string;

    /**
     * A document whose only marker-like line is escaped, so it is text.
     */
    abstract protected function escapedMarker(): string;

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function pagesWithAndWithoutBlocks(): iterable
    {
        yield 'a page with blocks' => [DocumentFixtures::pages()['formatting, lang and colours']];
        yield 'a page without blocks' => [[]];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pagesWithAndWithoutBlocks')]
    public function testADocumentWithoutMarkersReplacesThePageAfterTheQuestion(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $assembly = $this->save("Plain words, typed or pasted.\n\nA second paragraph.", $document);

        self::assertSame(['rich_text'], array_values(array_unique(array_column($assembly->blocks, 'type'))));
        self::assertSame([$blocks !== [], count($blocks)], [$assembly->replaced, count($assembly->removed)], 'every block of the page goes, after the question');
        self::assertSame($blocks !== [], $assembly->needsConfirmation());
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pagesWithAndWithoutBlocks')]
    public function testABrokenMarkerSavesNothingAndIsNeverTakenAsNoNotation(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $read = $this->codec->read(DocumentText::normalise($this->brokenMarker()), $document);
        $assembly = new DocumentAssembler($this->types)->assemble($read, $document, $this->codec);

        self::assertTrue($read->marked, 'a broken marker is notation, so the page is never replaced by mistake');
        self::assertNotSame([], $read->problems);
        self::assertSame([[], false], [$assembly->blocks, $assembly->isValid()]);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pagesWithAndWithoutBlocks')]
    public function testAnEscapedMarkerIsText(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $assembly = $this->save($this->escapedMarker(), $document);

        self::assertCount(1, $assembly->blocks);
        self::assertSame('rich_text', $assembly->blocks[0]['type']);
        $html = $assembly->blocks[0]['data']['html'] ?? '';
        self::assertIsString($html);
        self::assertStringNotContainsString('\\', $html, 'the escape is gone, the marker is words');
        self::assertSame($blocks !== [], $assembly->replaced);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pagesWithAndWithoutBlocks')]
    public function testAnEmptyDocumentRemovesEveryBlockAfterTheQuestion(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $assembly = $this->save("  \n\n", $document);

        self::assertSame([[], $blocks !== [], count($blocks)], [$assembly->blocks, $assembly->replaced, count($assembly->removed)]);
    }

    public function testA200BlockPageOpensAndSavesQuickly(): void
    {
        $page = [];
        while (count($page) < 200) {
            foreach (DocumentFixtures::pages()['every kind of block'] as $block) {
                $page[] = $block;
            }
        }
        $page = array_slice($page, 0, 200);
        $start = hrtime(true);
        $document = BlockDocument::open($page, $this->types);
        $assembly = $this->save($this->codec->write($document), $document);
        $milliseconds = (hrtime(true) - $start) / 1e6;

        self::assertSame($page, $assembly->blocks);
        // The admin budget for the editor (H-2.4, H-2.9) is checked end to end; this keeps the codec well inside it.
        self::assertLessThan(5_000, $milliseconds, 'milliseconds to open and save a 200-block page');
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function pages(): iterable
    {
        foreach (DocumentFixtures::pages() as $name => $blocks) {
            yield $name => [$blocks];
        }
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pages')]
    public function testOpeningAndSavingChangesNothing(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $text = $this->codec->write($document);
        $assembly = $this->save($text, $document);

        self::assertSame($blocks, $assembly->blocks);
        self::assertSame([0, [], [], false], [$assembly->moved, $assembly->removed, $assembly->changed, $assembly->needsConfirmation()]);
        self::assertSame(DocumentText::normalise($text), DocumentText::normalise($this->codec->write(BlockDocument::open($assembly->blocks, $this->types))), 'writing the saved blocks again gives the same document');
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pages')]
    public function testChangingOneBlockLeavesTheOthersExactlyAsTheyWere(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $changed = 0;
        foreach ($this->flatten($document->blocks) as $index => $block) {
            $edited = $this->edited($block);
            if ($edited === null) {
                continue;
            }
            $assembly = $this->save($this->codec->write($document->withBlocks($this->replace($document->blocks, $index, $edited))), $document);

            self::assertSame([], $assembly->problems);
            self::assertSame([(string) $block->ref], $assembly->changed, 'only the edited block changed');
            self::assertSame([0, []], [$assembly->moved, $assembly->removed]);
            self::assertSame(self::without($blocks, $this->pointer($document->blocks, $index)), self::without($assembly->blocks, $this->pointer($document->blocks, $index)), 'every other block is exactly as it was');
            ++$changed;
        }
        self::assertSame($blocks === [] ? 0 : $changed, $changed);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    #[DataProvider('pages')]
    public function testReorderingGivesTheSameBlocksInTheNewOrder(array $blocks): void
    {
        $document = BlockDocument::open($blocks, $this->types);
        $assembly = $this->save($this->codec->write($document->withBlocks(array_reverse($document->blocks))), $document);

        self::assertSame(array_reverse($blocks), $assembly->blocks);
        self::assertSame([[], [], false], [$assembly->changed, $assembly->removed, $assembly->needsConfirmation()]);
        self::assertSame(count($blocks) < 2 ? 0 : count($blocks) - 1, $assembly->moved);
    }

    public function testBlocksMoveIntoOutOfAndBetweenColumns(): void
    {
        $blocks = DocumentFixtures::pages()['nested columns'];
        $document = BlockDocument::open($blocks, $this->types);
        [$columns, $after, $second] = $document->blocks;
        $left = $columns->places['columns.1'];
        $right = $columns->places['columns.3'];
        // The left heading goes to the top, the text after the columns into the empty column, and the right table into
        // the second columns block, at its start.
        $moved = [
            $left[0],
            new DocumentBlock($columns->type, $columns->ref, $columns->data, $columns->styles, ['columns.1' => [$left[1]], 'columns.2' => [$after], 'columns.3' => [$right[0]]]),
            new DocumentBlock($second->type, $second->ref, $second->data, $second->styles, ['columns.1' => [$right[1], ...$second->places['columns.1']], 'columns.2' => $second->places['columns.2']]),
        ];
        $assembly = $this->save($this->codec->write($document->withBlocks($moved)), $document);

        $column = static fn (mixed ...$blocks): array => ['blocks' => $blocks];
        $left = self::column($blocks[0], 0);
        $right = self::column($blocks[0], 2);
        $expected = [
            $left[0],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [$column($left[1]), $column($blocks[1]), $column($right[0])]], 'styles' => ['width' => 'wide']],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [$column($right[1], ...self::column($blocks[2], 0)), $column(...self::column($blocks[2], 1))]]],
        ];
        self::assertSame($expected, $assembly->blocks);
        self::assertSame([[], 3], [$assembly->removed, $assembly->moved]);
        self::assertSame([], $assembly->changed, 'blocks that only moved are kept exactly, and so are the columns blocks’ own fields');
    }

    public function testARemovedBlockIsListedAndAskedAbout(): void
    {
        $blocks = DocumentFixtures::pages()['nested columns'];
        $document = BlockDocument::open($blocks, $this->types);
        $assembly = $this->save($this->codec->write($document->withBlocks([$document->blocks[1], $document->blocks[2]])), $document);

        self::assertSame([$blocks[1], $blocks[2]], $assembly->blocks);
        self::assertTrue($assembly->needsConfirmation());
        self::assertFalse($assembly->replaced);
        self::assertSame(['b1', 'b2', 'b3', 'b4', 'b5'], array_map(static fn (DocumentBlock $block): string => (string) $block->ref, $this->flatten([$document->blocks[0]])));
        self::assertCount(5, $assembly->removed, 'the columns block and the four blocks in it');
    }

    public function testARefUsedTwiceAnUnknownRefAndAnUnknownTypeSaveNothing(): void
    {
        $blocks = DocumentFixtures::pages()['formatting, lang and colours'];
        $document = BlockDocument::open($blocks, $this->types);
        $first = $document->blocks[0];
        foreach ([
            'used twice' => [$first, $document->blocks[1], $first],
            'not on the page' => [new DocumentBlock('rich_text', 'b9', ['html' => '<p>x</p>']), ...$document->blocks],
            'another type' => [new DocumentBlock('heading', 'b1', ['text' => 'x', 'level' => 2]), $document->blocks[1]],
            'unknown type' => [...$document->blocks, new DocumentBlock('acme.nothing', data: [])],
        ] as $case => $written) {
            $read = $this->codec->read($this->codec->write($document->withBlocks($written)), $document);
            $assembly = new DocumentAssembler($this->types)->assemble($read, $document, $this->codec);

            self::assertFalse($assembly->isValid(), $case);
            self::assertSame([], $assembly->blocks, $case . ': nothing to save');
            self::assertContainsOnlyInstancesOf(DocumentProblem::class, $assembly->problems);
        }
    }

    public function testLockedBlocksKeepTheirDataAndCanBeMoved(): void
    {
        $blocks = DocumentFixtures::pages()['module and locked blocks'];
        $document = BlockDocument::open($blocks, $this->types);
        self::assertSame([false, true, true, true, true, false, false], array_map(static fn (DocumentBlock $block): bool => $block->locked, $document->blocks));
        $assembly = $this->save($this->codec->write($document->withBlocks(array_reverse($document->blocks))), $document);

        self::assertSame(array_reverse($blocks), $assembly->blocks);
    }

    public function testADocumentWithoutAnyBlocksRemovesEveryBlockAfterAConfirmation(): void
    {
        $document = BlockDocument::open(DocumentFixtures::pages()['landing layout'], $this->types);
        $assembly = $this->save('', $document);

        self::assertSame([], $assembly->blocks);
        self::assertTrue($assembly->replaced);
        self::assertCount(3, $assembly->removed);
    }

    /**
     * Reads and assembles a document, which must have no problems.
     */
    protected function save(string $text, BlockDocument $document): Assembly
    {
        $read = $this->codec->read(DocumentText::normalise($text), $document);
        self::assertSame([], array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $read->problems), 'the document can be read');
        $assembly = new DocumentAssembler($this->types)->assemble($read, $document, $this->codec);
        self::assertSame([], array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $assembly->problems));

        return $assembly;
    }

    /**
     * The block with one of its text fields changed, or null when it has none (a locked block, a divider).
     */
    private function edited(DocumentBlock $block): ?DocumentBlock
    {
        $schema = $this->types->get($block->type)?->schema() ?? [];
        if ($block->locked) {
            return null;
        }
        if ($block->type === 'table') {
            $data = $block->data;
            $data['caption'] = 'Changed caption';

            return new DocumentBlock($block->type, $block->ref, $data, $block->styles, $block->places);
        }
        foreach ($block->data as $name => $value) {
            $property = BlockData::properties($schema)[$name] ?? [];
            if (is_string($value) && in_array(ControlKind::of($property), [ControlKind::Text, ControlKind::Textarea, ControlKind::Code], true)) {
                $data = $block->data;
                $data[$name] = $value . ' changed';

                return new DocumentBlock($block->type, $block->ref, $data, $block->styles, $block->places);
            }
            if (is_string($value) && ControlKind::of($property) === ControlKind::Html) {
                $data = $block->data;
                $data[$name] = $value . '<p>Changed.</p>';

                return new DocumentBlock($block->type, $block->ref, $data, $block->styles, $block->places);
            }
        }

        return null;
    }

    /**
     * The blocks in a column of a columns block.
     *
     * @param array<string, mixed> $block
     *
     * @return list<mixed>
     */
    private static function column(array $block, int $column): array
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $columns = is_array($data['columns'] ?? null) ? $data['columns'] : [];
        $item = is_array($columns[$column] ?? null) ? $columns[$column] : [];

        return is_array($item['blocks'] ?? null) ? array_values($item['blocks']) : [];
    }

    /**
     * Every block of the document in reading order, nested ones too.
     *
     * @param list<DocumentBlock> $blocks
     *
     * @return list<DocumentBlock>
     */
    protected function flatten(array $blocks): array
    {
        $flat = [];
        foreach ($blocks as $block) {
            $flat[] = $block;
            foreach ($block->places as $children) {
                $flat = [...$flat, ...$this->flatten($children)];
            }
        }

        return $flat;
    }

    /**
     * @param list<DocumentBlock> $blocks
     *
     * @return list<DocumentBlock>
     */
    private function replace(array $blocks, int $index, DocumentBlock $with, int &$seen = 0): array
    {
        $replaced = [];
        foreach ($blocks as $block) {
            if ($seen++ === $index) {
                $replaced[] = $with;
                continue;
            }
            $places = [];
            foreach ($block->places as $key => $children) {
                $places[$key] = $this->replace($children, $index, $with, $seen);
            }
            $replaced[] = new DocumentBlock($block->type, $block->ref, $block->data, $block->styles, $places, $block->line, $block->locked);
        }

        return $replaced;
    }

    /**
     * Where the block with the reading-order index is: its top-level index and, inside columns, its place there.
     *
     * @param list<DocumentBlock> $blocks
     *
     * @return list<int|string>
     */
    private function pointer(array $blocks, int $index, int &$seen = 0): array
    {
        foreach ($blocks as $at => $block) {
            if ($seen++ === $index) {
                return [$at];
            }
            foreach ($block->places as $key => $children) {
                $inside = $this->pointer($children, $index, $seen);
                if ($inside !== []) {
                    return [$at, $key, ...$inside];
                }
            }
        }

        return [];
    }

    /**
     * The blocks without the one at the pointer (inside columns: without that block in its column).
     *
     * @param list<array<array-key, mixed>> $blocks
     * @param list<int|string>              $pointer
     *
     * @return list<array<array-key, mixed>>
     */
    private static function without(array $blocks, array $pointer): array
    {
        $at = (int) $pointer[0];
        if (count($pointer) === 1) {
            unset($blocks[$at]);

            return array_values($blocks);
        }
        $parts = explode('.', (string) $pointer[1]);
        /** @var array{data: array<string, mixed>} $container */
        $container = $blocks[$at];
        if (count($parts) === 1) {
            /** @var list<array<array-key, mixed>> $inside */
            $inside = $container['data'][$parts[0]];
            $container['data'][$parts[0]] = self::without($inside, array_slice($pointer, 2));
        } else {
            /** @var list<array{blocks: list<array<array-key, mixed>>}> $items */
            $items = $container['data'][$parts[0]];
            $items[(int) $parts[1] - 1]['blocks'] = self::without($items[(int) $parts[1] - 1]['blocks'], array_slice($pointer, 2));
            $container['data'][$parts[0]] = $items;
        }
        $blocks[$at] = $container;

        return $blocks;
    }
}
