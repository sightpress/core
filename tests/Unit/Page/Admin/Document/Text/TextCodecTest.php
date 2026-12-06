<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document\Text;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Template\Translations;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\Text\TextCodec;
use SightPress\Core\Page\Admin\Document\Text\TextFrame;
use SightPress\Core\Page\Admin\Document\Text\TextPlain;
use SightPress\Core\Page\Admin\Document\Text\TextReading;
use SightPress\Core\Page\Admin\Document\Text\TextWords;
use SightPress\Core\Tests\Support\Document\DocumentCodecTestCase;

/**
 * The text-only editor's codec (PE-3): the round-trip properties every codec has (an unchanged or only moved block keeps
 * all its formatting), then the cases of its notation.
 */
#[CoversClass(TextCodec::class)]
#[CoversClass(TextFrame::class)]
#[CoversClass(TextReading::class)]
#[CoversClass(TextPlain::class)]
#[CoversClass(TextWords::class)]
#[UsesNamespace('SightPress\Core')]
final class TextCodecTest extends DocumentCodecTestCase
{
    protected function codec(BlockTypeCatalogue $types): DocumentCodec
    {
        return new TextCodec($types);
    }

    protected function brokenMarker(): string
    {
        return "Some words.\n\n[Blok 1: Text]";
    }

    protected function escapedMarker(): string
    {
        return "\\[Block 1: Text]\nis how a block starts.";
    }

    public function testWritesBlocksWithLabelsInTheAdminLanguage(): void
    {
        $blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Opening hours', 'level' => 3]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>From <strong>9</strong>, see <a href="/hours">the hours</a>.</p><ul><li>One</li><li>Two</li></ul><ol start="3"><li>Three</li></ol>'], 'styles' => ['spacing' => 'large']],
            ['type' => 'image', 'version' => 1, 'data' => ['media' => 4, 'alt' => "Two\nlines", 'decorative' => false]],
            ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Hours', 'row_headings' => true, 'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end']], 'rows' => [['cells' => [['html' => 'Mon'], ['html' => '9 | 10<br>or 11']]], ['cells' => [[], ['html' => 'x']]]]]],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>[Not a marker]</p>']]]], ['blocks' => []]]]],
        ];
        $english = $this->codec->write(BlockDocument::open($blocks, $this->types));
        $portuguese = new TextCodec($this->types, Translations::fromDirectories([dirname(__DIR__, 6) . '/resources/translations']), 'pt-PT');

        self::assertSame(<<<'TEXT'
            [Block 1: Heading]
            Level: 3
            Opening hours
            [End of block 1]

            [Block 2: Text]
            Look, Space above and below: Large
            From 9, see the hours </hours>.

            - One
            - Two

            3. Three
            [End of block 2]

            [Block 3: Image]
            Image: 4
            Alternative text: Two\nlines
            The picture is only decoration: screen readers skip it: No
            [End of block 3]

            [Block 4: Table]
            Caption: Hours
            First column is headings: Yes
            Alignment: start | end
            Columns: Day | Opens
            Row: Mon | 9 \| 10\nor 11
            Row:  | x
            [End of block 4]

            [Block 5: Columns]
            [Column 1]
            [Block 6, Column 1, block 1: Text]
            \[Not a marker]
            [End of block 6]
            [Column 2]
            [End of block 5]
            TEXT, $english);
        $written = $portuguese->write(BlockDocument::open($blocks, $this->types));
        self::assertStringStartsWith("[Bloco 1: Título]\nNível: 3\nOpening hours\n[Fim do bloco 1]", $written);
        $read = $portuguese->read($written, BlockDocument::open($blocks, $this->types));
        self::assertSame([], array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $read->problems), 'read back in the language it was written in');
    }

    public function testReadsPlainTextBackAsTextBlocks(): void
    {
        $document = BlockDocument::open([], $this->types);
        $read = $this->codec->read("Some words, and our page <https://example.org/a>.\n\n- One\n- Two\n\n| Not | a table |\n\n2. Two\n3. Three\n\n\\- not a list\n\\[not a marker]", $document);

        self::assertFalse($read->marked);
        self::assertSame([['html' => '<p>Some words, <a href="https://example.org/a">and our page</a>.</p><ul><li>One</li><li>Two</li></ul><p>| Not | a table |</p><ol start="2"><li>Two</li><li>Three</li></ol><p>- not a list<br>[not a marker]</p>']], array_map(static fn (DocumentBlock $block): array => $block->data, $read->blocks));
        self::assertCount(4, $this->codec->read(str_repeat(str_repeat('word ', 2_000) . "\n\n", 13), $document)->blocks, 'split where a block would be too long');
    }

    public function testNewBlocksTablesAndLooksAreReadByTheirLabels(): void
    {
        $read = $this->codec->read(<<<'TEXT'
            [New block: Table]
            Caption: Prices
            Alignment: center | end
            Columns: Ticket | Price
            Row: Adult | £4
            Row: Child | \|free\| or \\n
            [End of new block]
            [New block: Image]
            Look, Width: Wide
            Image: 4
            Alternative text: A dog
            [End of new block]
            [New block: Heading]
            Level: 4
            Getting here
            [End of new block]
            [New block: Hero]
            Layout: Picture behind the text
            Button 1, Button text: Go
            [End of new block]
            TEXT, BlockDocument::open([], $this->types));

        self::assertSame([], array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $read->problems));
        self::assertSame([
            ['table', ['caption' => 'Prices', 'columns' => [['heading' => 'Ticket', 'align' => 'center'], ['heading' => 'Price', 'align' => 'end']], 'rows' => [['cells' => [['html' => 'Adult'], ['html' => '£4']]], ['cells' => [['html' => 'Child'], ['html' => '|free| or \\n']]]]], []],
            ['image', ['media' => 4, 'alt' => 'A dog'], ['width' => 'wide']],
            ['heading', ['text' => 'Getting here', 'level' => 4], []],
            ['hero', ['layout' => 'image_background', 'buttons' => [['text' => 'Go']]], []],
        ], array_map(static fn (DocumentBlock $block): array => [$block->type, $block->data, $block->styles], $read->blocks));
    }

    public function testSaysWhatCantBeRead(): void
    {
        $document = BlockDocument::open([['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>A</p>']]], $this->types);

        self::assertSame([
            'Line 1: This end marker has no block to end. To write a line in square brackets as text, start it with \\[.',
            'Line 2: “Spaceship” isn’t a kind of block on this site. Write the block’s kind as the block view names it, such as Text or Picture.',
            'Line 3: This end marker doesn’t match the block that is open here, which starts on line 2.',
            'Line 4: This line looks like a block marker but can’t be read. A block starts with a line such as “[Block 4: Picture]” or “[New block: Text]” and ends with “[End of block 4]” or “[End of new block]”. To write a line in square brackets as text, start it with \\[.',
            'Line 2: This block has no end marker. Add a line such as “[End of new block]” where it ends.',
        ], $this->problems($this->codec->read("[End of block 1]\n[New block: Spaceship]\n[End of block 3]\n[Something else]", $document)));
        self::assertSame([
            'Line 2, the new Image block: This look can’t be read. Write it as “Look, Space above and below: …”, with a look the block view offers for this block.',
            'Line 3, the new Image block: This line isn’t a field of the block. Write fields as “Label: value”, one on each line.',
            'Line 4, the new Image block: This block has no field called “Colour”.',
        ], $this->problems($this->codec->read("[New block: Image]\nLook, Width: Enormous\njust words\nColour: red\n[End of new block]", $document)));
        self::assertSame([
            'Line 2, the new Table block: This line isn’t part of a table. A table is written with Caption:, First column is headings:, Alignment:, Columns: and Row: lines.',
            'Line 3, the new Table block: Write the table’s column headings on a Columns: line before its rows.',
        ], $this->problems($this->codec->read("[New block: Table]\nNonsense\nRow: a | b\n[End of new block]", $document)));
        self::assertSame([
            'Line 2, the new Table block: The Alignment: line has 1 column, but the table has 2. Write start, center or end for each column.',
            'Line 4, the new Table block: This row has 1 cell, but the table has 2 columns. Split the cells with |, an empty one between two bars.',
        ], $this->problems($this->codec->read("[New block: Table]\nAlignment: end\nColumns: a | b\nRow: only one\n[End of new block]", $document)));
        self::assertSame(['Line 2, the new Heading block: The level of a heading is a number from 2 to 6.'], $this->problems($this->codec->read("[New block: Heading]\nLevel: two\nWords\n[End of new block]", $document)));
        self::assertSame([
            'Line 2: A block can’t start inside this one: only blocks that hold blocks, such as columns, can. End this block with its end marker first.',
            'Line 4: A block can’t start inside this one: only blocks that hold blocks, such as columns, can. End this block with its end marker first.',
            'Line 5, the new Text block: Say where this block goes in the block around it, with a line such as “[Column 1]” before it.',
        ], $this->problems($this->codec->read("[New block: Text]\n[New block: Text]\n[End of new block]\n[New block: Columns]\n[New block: Text]\nx\n[End of new block]\n[End of new block]\n[End of new block]", $document)));
    }

    public function testListsTheFormattingThatChangedBlocksLose(): void
    {
        $blocks = [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p><strong>Bold</strong> <em>and</em> <span lang="fr">oui</span> <span style="color: #c00">red</span> <abbr title="x">X</abbr> <code>c</code></p>']],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Plain</p>']],
            ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'T', 'columns' => [['heading' => 'A']], 'rows' => [['cells' => [['html' => '<mark>m</mark>']]]]]],
            ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'tip', 'html' => '<p dir="rtl"><s>x</s></p>']],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p lang="de">Nur Sprache</p>']],
        ];
        $document = BlockDocument::open($blocks, $this->types);
        $codec = new TextCodec($this->types);
        $changed = new \SightPress\Core\Page\Admin\Document\Assembly(changed: ['b1', 'b2', 'b3', 'b4', 'b5']);

        [$lost, $lang] = $codec->losses($document, $changed);

        self::assertSame([
            'block 1 (Text) loses: bold, italics, colours, abbreviations and code',
            'block 3 (Table) loses: highlighting',
            'block 4 (Callout) loses: the direction of a phrase (dir) and crossing out',
        ], array_map(strval(...), $lost));
        self::assertSame(['block 1 (Text)', 'block 5 (Text)'], array_map(strval(...), $lang));
        [$replacedLost, $replacedLang] = $codec->losses($document, new \SightPress\Core\Page\Admin\Document\Assembly(replaced: true));
        self::assertSame([3, 2], [count($replacedLost), count($replacedLang)], 'a document without notation loses the formatting of every block');
    }

    public function testBlankLinesNestedTextAndOtherLanguages(): void
    {
        $document = BlockDocument::open([], $this->types);
        $read = $this->codec->read("[New block: Table]\nCaption: T\n\nFirst column is headings: No\nColumns: A\n\nRow: x\n[End of new block]\n[New block: Image]\n\nImage: 3\n\nAlternative text: B\n[End of new block]\n[New block: Heading]\n\nLevel: 2\nTitle\n[End of new block]", $document);

        self::assertSame([['caption' => 'T', 'columns' => [['heading' => 'A']], 'rows' => [['cells' => [['html' => 'x']]]]], ['media' => 3, 'alt' => 'B'], ['text' => 'Title', 'level' => 2]], array_map(static fn (DocumentBlock $block): array => $block->data, $read->blocks));
        self::assertSame("A\n\n- B", TextPlain::write('<div><p>A</p><ul><li>B</li></ul></div>'));
        self::assertInstanceOf(TextCodec::class, $this->codec instanceof TextCodec ? $this->codec->inLanguage('pt-PT') : null);
        $faq = BlockDocument::open([['type' => 'faq', 'version' => 1, 'data' => ['items' => [['question' => 'Q', 'answer' => '<p><strong>A</strong></p>']]]]], $this->types);
        self::assertSame(['block 1 (Questions and answers) loses: bold'], array_map(strval(...), new TextCodec($this->types)->losses($faq, new \SightPress\Core\Page\Admin\Document\Assembly(changed: ['b1']))[0]));
    }

    /**
     * @return list<string>
     */
    private function problems(ReadDocument $read): array
    {
        return array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $read->problems);
    }
}
