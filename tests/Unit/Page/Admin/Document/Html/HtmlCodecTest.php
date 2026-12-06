<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document\Html;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\Html\HtmlCleaning;
use SightPress\Core\Page\Admin\Document\Html\HtmlCodec;
use SightPress\Core\Page\Admin\Document\Html\HtmlFrame;
use SightPress\Core\Page\Admin\Document\Html\HtmlReading;
use SightPress\Core\Page\Admin\Document\Html\HtmlTable;
use SightPress\Core\Tests\Support\Document\DocumentCodecTestCase;

/**
 * The HTML editor's codec (PE-2): the round-trip properties every codec has, then the cases of its notation.
 */
#[CoversClass(HtmlCodec::class)]
#[CoversClass(HtmlFrame::class)]
#[CoversClass(HtmlReading::class)]
#[CoversClass(HtmlTable::class)]
#[CoversClass(HtmlCleaning::class)]
#[UsesNamespace('SightPress\Core')]
final class HtmlCodecTest extends DocumentCodecTestCase
{
    protected function codec(BlockTypeCatalogue $types): DocumentCodec
    {
        return new HtmlCodec($types);
    }

    protected function brokenMarker(): string
    {
        return '<p>Some words.</p><sp-block ref="b1">';
    }

    protected function escapedMarker(): string
    {
        return '<p>&lt;sp-block ref="b1" type="image"&gt; is how a block starts.</p>';
    }

    public function testWritesEveryBlockAsAnSpBlockWithItsFieldsOrItsHtml(): void
    {
        $blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Opening <hours>', 'level' => 3]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>From <strong>9</strong>.</p>'], 'styles' => ['align' => 'center']],
            ['type' => 'image', 'version' => 1, 'data' => ['media' => 4, 'alt' => 'A & B </sp-field>']],
            ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'tip', 'html' => '<p>Press <kbd>Tab</kbd>.</p>']],
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Level one', 'level' => 1]],
            ['type' => 'gone.type', 'version' => 1, 'data' => ['x' => 1]],
        ];

        self::assertSame(<<<'HTML'
            <sp-block ref="b1" type="heading">
            <h3>Opening &lt;hours&gt;</h3>
            </sp-block>

            <sp-block ref="b2" type="rich_text" align="center">
            <p>From <strong>9</strong>.</p>
            </sp-block>

            <sp-block ref="b3" type="image">
            <sp-field name="media">4</sp-field>
            <sp-field name="alt">A &amp; B &lt;/sp-field&gt;</sp-field>
            </sp-block>

            <sp-block ref="b4" type="callout">
            <sp-field name="kind">tip</sp-field>
            <sp-field name="html"><p>Press <kbd>Tab</kbd>.</p></sp-field>
            </sp-block>

            <sp-block ref="b5" type="heading">
            <sp-field name="text">Level one</sp-field>
            <sp-field name="level">1</sp-field>
            </sp-block>

            <sp-block ref="b6" type="gone.type">
            </sp-block>
            HTML, $this->codec->write(BlockDocument::open($blocks, $this->types)));
    }

    public function testSaysWhatCleaningTakesOut(): void
    {
        $read = $this->codec->read(<<<'HTML'
            <sp-block type="rich_text">
            <p onclick="steal()">Hi <a href="javascript:alert(1)">there</a></p><script>alert(1)</script><img src="/x.png" alt="x"><sp-blockx>?</sp-blockx>
            </sp-block>
            <p>&lt;sp-block type="image"&gt; is text here.</p>
            HTML, BlockDocument::open([], $this->types));

        self::assertSame([], $read->problems);
        self::assertSame([
            'the new Text block: <script> isn’t allowed here and is taken out when you save.',
            'the new Text block: a picture (<img>) is taken out when you save: pictures go in an Image block.',
            'the new Text block: <sp-blockx> isn’t allowed here and is taken out when you save.',
            'the new Text block: event handlers (such as onclick) are taken out when you save.',
            'the new Text block: a link to a javascript: address is taken out when you save.',
        ], array_map(strval(...), $read->removed));
        self::assertSame('<p>&lt;sp-block type="image"&gt; is text here.</p>', $read->blocks[1]->data['html'] ?? null);
    }

    public function testPastedTablesAreTakenApartAndTheirHeadingsNeverGuessed(): void
    {
        $document = BlockDocument::open([], $this->types);
        $read = $this->codec->read(<<<'HTML'
            <h2>Prices</h2>
            <table dir="rtl"><caption>Tickets <em>today</em></caption>
            <tr><th style="text-align: left">Ticket</th><th align="right">Price</th><th align="middle"><b>Note</b></th></tr>
            <tr><th>Adult</th><td><p>One</p><p>Two</p></td><td></td></tr>
            <tfoot><tr><th>Total</th><td>£9</td><td>-</td></tr></tfoot>
            </table>
            <table><tr><td>No</td><td>headings</td></tr></table>
            HTML, $document);

        self::assertSame([], $read->problems);
        self::assertSame([
            ['heading', ['text' => 'Prices', 'level' => 2]],
            ['table', ['caption' => 'Tickets today', 'row_headings' => true, 'columns' => [['heading' => 'Ticket', 'align' => 'end'], ['heading' => 'Price'], ['heading' => 'Note']], 'rows' => [['cells' => [['html' => 'Adult'], ['html' => '<p>One</p><p>Two</p>'], []]], ['cells' => [['html' => 'Total'], ['html' => '£9'], ['html' => '-']]]]]],
            ['table', ['columns' => [[], []], 'rows' => [['cells' => [['html' => 'No'], ['html' => 'headings']]]]]],
        ], array_map(static fn (DocumentBlock $block): array => [$block->type, $block->data], $read->blocks));
        self::assertSame([
            'the new Table block: a caption is plain text, so its formatting was taken out.',
            'the new Table block: the rows of the table’s <tfoot> became its last rows.',
            'the new Table block: a column heading is plain text, so its formatting was taken out.',
            'the new Table block, row 1, column 2: <p> is made into lines in a table cell, which holds text only; its words are kept.',
        ], array_map(strval(...), $read->removed));
    }

    public function testMergedCellsNestedTablesAndMixedRowHeadingsAreErrorsNamingTheCell(): void
    {
        $read = $this->codec->read(<<<'HTML'
            <sp-block type="table">
            <table>
            <thead><tr><th colspan="2">Both</th></tr><tr><th>A</th><th>B</th></tr></thead>
            <tr><th>1</th><td rowspan="2">2</td></tr>
            <tr><td>3</td><td><table><tr><td>x</td></tr></table></td></tr>
            <tr><td>only one</td></tr>
            </table>
            </sp-block>
            HTML, BlockDocument::open([], $this->types));

        self::assertSame([
            'Line 2, the new Table block: A table can have only one heading row, but this one has 2 in its <thead>. Make the others ordinary rows.',
            'Line 2, the new Table block: Column 1 of the heading row is merged with other cells (colspan). Split it into one cell for each column.',
            'Line 2, the new Table block: Some rows start with a heading cell (<th>) and some don’t. Start every row with one, so its first cell names the row, or none.',
            'Line 2, the new Table block: Row 1, column 2 is merged with other cells (rowspan). Split it into one cell for each column and row.',
            'Line 2, the new Table block: Row 2, column 2 has a table inside it. Tables can’t be put inside tables: make it a table of its own.',
            'Line 2, the new Table block: Row 2 has 2 cells, but the table has 1 column. Give every row one cell for each column; an empty one is <td></td>.',
        ], $this->problems($read));
    }

    public function testMarkersThatCantBeReadAreErrors(): void
    {
        $document = BlockDocument::open([['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>A</p>']]], $this->types);

        self::assertSame([
            'Line 1: This </sp-block> has no <sp-block> before it.',
            'Line 2: This <sp-block> needs a type, such as type="image".',
            'Line 2: “x4” isn’t a block number. Block numbers are written like b4; leave ref out for a new block.',
            'Line 4: This </sp-field> has no <sp-field> before it.',
            'Line 5: This </sp-place> has no <sp-place> before it.',
            'Line 6: An <sp-place> can only be inside a block that holds blocks, such as columns.',
            'Line 2: This <sp-block> has no </sp-block> to end it.',
        ], $this->problems($this->codec->read(implode("\n", ['</sp-block>', '<sp-block ref="x4">', '<sp-field name="a">b</sp-field>', '</sp-field>', '</sp-place>', '<sp-place name="x">']), $document)));
        self::assertSame(['Line 1: This <sp-field> has no </sp-field> after it.'], $this->problems($this->codec->read('<sp-field name="a">b', $document)));
        self::assertSame(['Line 1: An <sp-field> can only be inside an <sp-block>.'], $this->problems($this->codec->read('<sp-field name="a">b</sp-field>', $document)));
        self::assertSame([
            'Line 2: A Columns block has no place called “rows.1”.',
            'Line 3: A block inside another block must be inside an <sp-place>, such as <sp-place name="columns.1">.',
        ], $this->problems($this->codec->read("<sp-block type=\"columns\">\n<sp-place name=\"rows.1\"></sp-place>\n<sp-block type=\"rich_text\"><p>x</p></sp-block>\n</sp-block>", $document)));
    }

    public function testContentBlocksSayWhatTheyHold(): void
    {
        $document = BlockDocument::open([], $this->types);

        self::assertSame([
            'Line 1, the new Heading block: A heading block holds one heading, such as <h2>Opening hours</h2>.',
            'Line 2, the new Table block: A table block holds one <table> and nothing else.',
            'Line 3, the new Text block: A table can’t be inside a text block. Move it after the text block’s </sp-block>, where it becomes a table block.',
            'Line 4, the new Image block: This block’s values go in <sp-field name="…">…</sp-field> elements; there can’t be other text or HTML in it.',
            'Line 5, the new Heading block: The page title is the only level-1 heading. Use <h2> to <h6> instead of <h1>.',
        ], $this->problems($this->codec->read(implode("\n", [
            '<sp-block type="heading"><p>Not a heading</p></sp-block>',
            '<sp-block type="table"><p>Before</p><table><tr><td>x</td></tr></table></sp-block>',
            '<sp-block type="rich_text"><table><tr><td>x</td></tr></table></sp-block>',
            '<sp-block type="image">stray<sp-field name="media">1</sp-field></sp-block>',
            '<h1>Title</h1>',
        ]), $document)));
        self::assertSame(['Line 1, the new Columns block: This block’s values go in <sp-field name="…">…</sp-field> elements; there can’t be other text or HTML in it.'], $this->problems($this->codec->read('<sp-block type="columns"><sp-place name="columns.1"><p>Stray</p></sp-place></sp-block>', $document)));
        $read = $this->codec->read('<sp-block type="table"><sp-field name="caption">Hours</sp-field><table><tr><th>Day</th></tr><tr><td>Mon</td></tr></table></sp-block>', $document);
        self::assertSame(['columns' => [['heading' => 'Day']], 'rows' => [['cells' => [['html' => 'Mon']]]], 'caption' => 'Hours'], $read->blocks[0]->data, 'a caption as a field, then the table');
        $read = $this->codec->read('<sp-block type="heading"><h4>A <em>formatted</em> heading</h4></sp-block><sp-block type="rich_text"></sp-block><sp-block type="table"><sp-field name="caption">Only a caption</sp-field></sp-block>', $document);
        self::assertSame([['text' => 'A formatted heading', 'level' => 4], [], ['caption' => 'Only a caption']], array_map(static fn (DocumentBlock $block): array => $block->data, $read->blocks));
        self::assertSame(['the new Heading block: a heading is plain text, so its formatting was taken out.'], array_map(strval(...), $read->removed));
    }

    /**
     * @return list<string>
     */
    private function problems(ReadDocument $read): array
    {
        return array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $read->problems);
    }
}
