<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\Assembly;
use SightPress\Core\Page\Admin\Document\AssemblyState;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentAssembler;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\DocumentText;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Template\Message;
use SightPress\Core\Tests\Support\Document\CoreBlockTypes;
use SightPress\Core\Tests\Support\Document\JsonDocumentCodec;

/**
 * What the shared document rules refuse, and the parts around them (ADR-0095).
 */
#[CoversClass(DocumentAssembler::class)]
#[CoversClass(AssemblyState::class)]
#[CoversClass(Assembly::class)]
#[CoversClass(BlockDocument::class)]
#[CoversClass(DocumentBlock::class)]
#[CoversClass(DocumentProblem::class)]
#[CoversClass(DocumentText::class)]
#[CoversClass(ReadDocument::class)]
#[UsesNamespace('SightPress\Core')]
final class DocumentRulesTest extends TestCase
{
    private BlockTypeCatalogue $types;

    protected function setUp(): void
    {
        $this->types = CoreBlockTypes::catalogue();
    }

    public function testGivesEveryBlockARefInReadingOrder(): void
    {
        $blocks = [
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [['type' => 'heading', 'version' => 1, 'data' => ['text' => 'A', 'level' => 2]]]], ['blocks' => []]]]],
            ['type' => 'gone.type', 'version' => 1, 'data' => []],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => ['not a column', ['blocks' => ['not a block']]]]],
        ];
        $document = BlockDocument::open($blocks, $this->types);

        self::assertSame(['b1', 'b2', 'b3', 'b4'], $document->refs());
        self::assertSame($blocks[0]['data']['columns'][0]['blocks'][0], $document->original('b2'));
        self::assertNull($document->original('b9'));
        self::assertSame([false, false, true, true], array_map($document->isLocked(...), $document->refs()), 'blocks that aren’t blocks lock the columns they are in');
        self::assertFalse($document->isLocked('b9'));
        self::assertSame([['', 0], ['b1:columns.1', 0], ['', 1], ['', 2]], array_map($document->location(...), $document->refs()));
        self::assertNull($document->location('b9'));
        self::assertSame('block 2 (Heading)', (string) $document->name('b2'));
        self::assertSame('block 3 (gone.type)', (string) $document->name('b3'));
        self::assertSame('block 9 (b9)', (string) $document->name('b9'));
        self::assertSame('the new Picture block', (string) BlockDocument::named(null, 'Picture'));
        self::assertSame(BlockDocument::basis($blocks), $document->basis);
        self::assertNotSame(BlockDocument::basis([]), $document->basis);
        self::assertSame($document->basis, $document->withBlocks([])->basis);
        self::assertSame([], $document->withBlocks([])->blocks);
        self::assertTrue(BlockDocument::open([['type' => 'rich_text', 'version' => 1, 'data' => ['html' => 'x'], 'styles' => ['x']]], $this->types)->isLocked('b1'), 'looks that aren’t key => value');
    }

    public function testRefusesWhatCantBeSaved(): void
    {
        $document = BlockDocument::open([
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>A</p>']],
            ['type' => 'gone.type', 'version' => 1, 'data' => []],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => []], ['blocks' => []]]]],
        ], $this->types);
        $deep = new DocumentBlock('heading', data: ['text' => 'Deep', 'level' => 2], line: 9);
        for ($depth = 0; $depth < BlockDocument::MAX_DEPTH; ++$depth) {
            $deep = new DocumentBlock('columns', data: ['columns' => [[], []]], places: ['columns.1' => [$deep]], line: 8 - $depth);
        }

        self::assertSame([
            'Line 2, block 2 (gone.type): This block can only be changed in the block view. Here it can be moved or removed, so leave its marker empty.',
            'Line 3, the new Every field block: A Every field block can only be added in the block view.',
            'Line 4, block 1 (Text): “align=sideways” isn’t a look this block can have.',
            'Line 4, block 1 (Text): “width=narrow” isn’t a look this block can have.',
            'Line 5, block 3 (Columns): This block has no place for blocks called “columns.9.blocks.x”.',
            'Line 6, the new Divider block: “variant=loud” isn’t a look this block can have.',
            'Line 9, the new Heading block: Blocks can be at most 4 deep inside other blocks.',
        ], $this->problems([
            new DocumentBlock('gone.type', 'b2', ['x' => 1], line: 2),
            new DocumentBlock(CoreBlockTypes::LOCKED, line: 3),
            new DocumentBlock('rich_text', 'b1', ['html' => 'B'], ['align' => 'sideways', 'width' => 'narrow'], line: 4),
            new DocumentBlock('columns', 'b3', ['columns' => [[], []]], places: ['columns.9.blocks.x' => []], line: 5),
            new DocumentBlock('divider', styles: ['variant' => 'loud'], line: 6),
            $deep,
        ], $document));
        self::assertSame(['Line 1: A block marker isn’t closed.'], $this->problems(null, $document, '[{'));
        $many = array_fill(0, BlockDocument::MAX_BLOCKS + 1, new DocumentBlock('divider'));
        self::assertSame(['The document has 1001 blocks, more than the 1000 a page can have. Split it into more pages.'], $this->problems($many, $document));
    }

    public function testSaysWhereTheBlockChecksFoundAProblem(): void
    {
        $assembly = new Assembly(places: ['/blocks/0' => [3, new Message('block 1 (Columns)')], '/blocks/0/data/columns/0/blocks/1' => [7, new Message('block 3 (Picture)')], '/blocks/1' => [12, new Message('the new Text block')]]);

        self::assertTrue($assembly->isValid());
        self::assertSame('Line 7, block 3 (Picture): Add the alternative text.', (string) $assembly->problemAt('/blocks/0/data/columns/0/blocks/1/data/alt', new Message('Add the alternative text.'))->text());
        self::assertSame('Line 3, block 1 (Columns): Too many columns.', (string) $assembly->problemAt('/blocks/0/data/columns', new Message('Too many columns.'))->text());
        self::assertSame('Line 12, the new Text block: Empty.', (string) $assembly->problemAt('/blocks/1', new Message('Empty.'))->text());
        self::assertSame('Too many blocks.', (string) $assembly->problemAt('/blocks', new Message('Too many blocks.'))->text());
        self::assertSame('Line 4: Not closed.', (string) new DocumentProblem(4, new Message('Not closed.'))->text());
        self::assertFalse(new Assembly(problems: [new DocumentProblem(0, new Message('x'))])->isValid());
    }

    public function testListsRemovedBlocksWithTheirFirstWords(): void
    {
        $blocks = [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>' . str_repeat('word ', 20) . '</p>']],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['style' => 'primary', 'text' => 'Go home', 'url' => '/']],
            ['type' => 'divider', 'version' => 1, 'data' => []],
            ['type' => 'image', 'version' => 1, 'data' => ['media' => 4]],
        ];
        $document = BlockDocument::open($blocks, $this->types);
        $codec = new JsonDocumentCodec($this->types);
        $assembly = new DocumentAssembler($this->types)->assemble(new ReadDocument([], true), $document, $codec);

        self::assertSame([
            'block 1 (Text): “word word word word word word word word word word word word…”',
            'block 2 (Call to action): “Go home”',
            'block 3 (Divider)',
            'block 4 (Image)',
        ], array_map(static fn (Message $removed): string => (string) $removed, $assembly->removed));
        self::assertFalse($assembly->replaced, 'a document with markers that leaves every block out removes them');
        self::assertTrue($assembly->needsConfirmation());
    }

    public function testAChangedBlockKeepsItsVersionAndTakesTheLooksWrittenInItsMarker(): void
    {
        $blocks = [['type' => 'rich_text', 'version' => 3, 'data' => ['html' => '<p>A</p>'], 'styles' => ['align' => 'center']], ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>B</p>'], 'styles' => ['align' => 'center']]];
        $document = BlockDocument::open($blocks, $this->types);
        $codec = new JsonDocumentCodec($this->types);
        $read = new ReadDocument([
            new DocumentBlock('rich_text', 'b1', ['html' => '<p>A, changed</p>'], ['width' => 'wide', 'align' => 'start']),
            new DocumentBlock('rich_text', 'b2', ['html' => '<p>B</p>'], ['align' => 'center', 'spacing' => 'medium']),
            new DocumentBlock('heading', data: ['text' => 'New', 'level' => 2], styles: ['spacing' => 'large']),
        ], true);
        $assembly = new DocumentAssembler($this->types)->assemble($read, $document, $codec);

        self::assertSame([
            ['type' => 'rich_text', 'version' => 3, 'data' => ['html' => '<p>A, changed</p>'], 'styles' => ['width' => 'wide']],
            $blocks[1],
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'New', 'level' => 2], 'styles' => ['spacing' => 'large']],
        ], $assembly->blocks, 'default looks written out are the same as not writing them');
        self::assertSame(['b1'], $assembly->changed);
        self::assertSame(['/blocks/0', '/blocks/1', '/blocks/2'], array_keys($assembly->places));
    }

    public function testAColumnsBlockWithChangedBlocksInsideKeepsItsOwnLooks(): void
    {
        $blocks = [['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>A</p>']]]], ['blocks' => []]]], 'styles' => ['width' => 'wide']]];
        $document = BlockDocument::open($blocks, $this->types);
        $read = new ReadDocument([new DocumentBlock('columns', 'b1', [], ['width' => 'wide'], ['columns.1' => [new DocumentBlock('rich_text', 'b2', ['html' => '<p>B</p>'])], 'columns.2' => []])], true);
        $assembly = new DocumentAssembler($this->types)->assemble($read, $document, new JsonDocumentCodec($this->types));

        self::assertSame([['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>B</p>']]]], ['blocks' => []]]], 'styles' => ['width' => 'wide']]], $assembly->blocks);
        self::assertSame(['b2'], $assembly->changed);
    }

    public function testNormalisesTheText(): void
    {
        self::assertSame("one\n\ntwo  x", DocumentText::normalise("\r\n\none  \r\n\t\r\ntwo  x \n\n"));
    }

    /**
     * @param list<DocumentBlock>|null $blocks
     *
     * @return list<string>
     */
    private function problems(?array $blocks, BlockDocument $document, string $text = ''): array
    {
        $codec = new JsonDocumentCodec($this->types);
        $read = $blocks === null ? $codec->read($text, $document) : new ReadDocument($blocks, true);

        return array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), new DocumentAssembler($this->types)->assemble($read, $document, $codec)->problems);
    }
}
