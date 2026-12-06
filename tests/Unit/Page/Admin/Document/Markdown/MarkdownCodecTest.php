<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document\Markdown;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownCodec;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownFrame;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownReading;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownState;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownTable;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownText;
use SightPress\Core\Tests\Support\Document\DocumentCodecTestCase;

/**
 * The Markdown editor's codec (PE-1): the round-trip properties every codec has, then the cases of its notation.
 */
#[CoversClass(MarkdownCodec::class)]
#[CoversClass(MarkdownFrame::class)]
#[CoversClass(MarkdownReading::class)]
#[CoversClass(MarkdownState::class)]
#[CoversClass(MarkdownTable::class)]
#[CoversClass(MarkdownText::class)]
#[UsesNamespace('SightPress\Core')]
final class MarkdownCodecTest extends DocumentCodecTestCase
{
    protected function codec(BlockTypeCatalogue $types): DocumentCodec
    {
        return new MarkdownCodec($types);
    }

    protected function brokenMarker(): string
    {
        return "Some words.\n\n::: blok image b1\n:::";
    }

    protected function escapedMarker(): string
    {
        return "\\::: block image b1\n\nWords after it.";
    }

    public function testWritesEveryBlockFencedWithItsFieldsOrItsContent(): void
    {
        $blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Opening *hours*', 'level' => 3]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>From <strong>9</strong>.</p><ol start="3"><li>Third</li><li>Fourth<ul><li>Inside</li></ul></li></ol><blockquote><p>Quoted</p></blockquote>'], 'styles' => ['align' => 'center']],
            ['type' => 'image', 'version' => 1, 'data' => ['media' => 4, 'alt' => "Two\nlines \\ and a backslash", 'decorative' => false]],
            ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Hours', 'row_headings' => true, 'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Note', 'align' => 'center']], 'rows' => [['cells' => [['html' => 'Mon'], ['html' => '9 | 10'], []]]]]],
            ['type' => 'gone.type', 'version' => 1, 'data' => ['x' => 1]],
        ];

        self::assertSame(<<<'MARKDOWN'
            ::: block heading b1
            ### Opening \*hours\*
            :::

            ::: block rich_text b2 align=center
            From **9**.

            3. Third
            4. Fourth
               - Inside

            > Quoted
            :::

            ::: block image b3
            media: 4
            alt: Two\nlines \\ and a backslash
            decorative: no
            :::

            ::: block table b4
            caption: Hours
            row_headings: yes

            | Day | Opens | Note |
            | --- | ---: | :---: |
            | Mon | 9 \| 10 |  |
            :::

            ::: block gone.type b5
            :::
            MARKDOWN, $this->codec->write(BlockDocument::open($blocks, $this->types)));
    }

    public function testADocumentWithoutMarkersBecomesNewBlocks(): void
    {
        $document = BlockDocument::open([], $this->types);
        $read = $this->codec->read(<<<'MARKDOWN'
            Some **words** with [a link](/a "Title") and ![a picture](/p.png).

            ## A plain heading

            ## A *formatted* heading

            ---

            | Day | Opens |
            | --- | :---: |
            | Mon | <span lang="fr">neuf</span> |

            # Title
            MARKDOWN, $document);

        self::assertFalse($read->marked);
        self::assertSame([
            ['rich_text', ['html' => '<p>Some <strong>words</strong> with <a href="/a">a link</a> and .</p>'], 1],
            ['heading', ['text' => 'A plain heading', 'level' => 2], 3],
            ['rich_text', ['html' => '<h2>A <em>formatted</em> heading</h2>'], 5],
            ['table', ['columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'center']], 'rows' => [['cells' => [['html' => 'Mon'], ['html' => '<span lang="fr">neuf</span>']]]]], 9],
        ], array_map(static fn (DocumentBlock $block): array => [$block->type, $block->data, $block->line], $read->blocks));
        self::assertSame([
            'Line 1, the new Text block: the title of a link was taken out: say where it goes in its words.',
            'Line 1, the new Text block: a picture was taken out: pictures go in an Image block.',
            'Line 7, the new Text block: a horizontal line (---) was taken out: use a Divider block.',
        ], array_map(strval(...), $read->removed));
        self::assertSame(['Line 13, the new Text block: The page title is the only level-1 heading. Start a heading with ## to ###### instead of #.'], $this->problems($read));
        self::assertSame([[], false], [$this->codec->read("  \n\n", $document)->blocks, $this->codec->read('', $document)->marked]);
    }

    public function testTablesWithTheWrongNumberOfCellsAreErrorsWithOrWithoutAMarker(): void
    {
        $document = BlockDocument::open([], $this->types);
        $table = "| A | B |\n| --- | --- |\n| 1 | 2 |\n| short |\n| 1 | 2 | 3 |\nno bars";
        $marked = $this->codec->read("::: block table\ncaption: T\n\n" . $table . "\n:::", $document);
        $unmarked = $this->codec->read("Text first.\n\n" . $table, $document);
        $separator = $this->codec->read("| A | B |\n| --- |\n| 1 | 2 |", $document);

        self::assertSame([
            'Line 9, the new Table block: This line comes right after a table but has no vertical bars. Leave an empty line after the table, or write the row with its bars.',
            'Line 7, the new Table block: This row has 1 cell, but the table has 2 columns. Write one cell for each column, an empty one as | |.',
            'Line 8, the new Table block: This row has 3 cells, but the table has 2 columns. Write one cell for each column, an empty one as | |.',
        ], $this->problems($marked));
        self::assertSame([
            'Line 8, the new Table block: This line comes right after a table but has no vertical bars. Leave an empty line after the table, or write the row with its bars.',
            'Line 6, the new Table block: This row has 1 cell, but the table has 2 columns. Write one cell for each column, an empty one as | |.',
            'Line 7, the new Table block: This row has 3 cells, but the table has 2 columns. Write one cell for each column, an empty one as | |.',
        ], $this->problems($unmarked));
        self::assertSame(['Line 2, the new Table block: The separator row has 1 column, but the heading row above it has 2. Give each column one --- (or :---: or ---:).'], $this->problems($separator));
        self::assertSame(['Line 5, the new Table block: A table block holds one table and nothing after it. Move this after the block’s end marker (:::).'], $this->problems($this->codec->read("::: block table\n| A |\n| --- |\n\nafter\n:::", $document)));
        self::assertSame(['Line 2, the new Text block: A table can’t be inside a text block. Move it after the text block’s end marker (:::), where it becomes a table block.'], $this->problems($this->codec->read("::: block rich_text\n| A |\n| --- |\n| 1 |\n:::", $document)));
    }

    public function testBrokenMarkersAreErrorsAndEscapedOnesText(): void
    {
        $document = BlockDocument::open([['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>A</p>']]], $this->types);

        self::assertSame([
            'Line 1: This line looks like a block marker but can’t be read. Write “::: block type” to start a block (with its number to keep it, such as “::: block image b4”) and “:::” to end it. To write three colons as text, start the line with \\:::.',
            'Line 2: This end marker has no block to end. To write three colons as text, start the line with \\:::.',
            'Line 3: “b” can’t be read in a block marker. After the type come the block’s number (such as b4) and its looks (such as spacing=large).',
            'Line 3: “x=Y” can’t be read in a block marker. After the type come the block’s number (such as b4) and its looks (such as spacing=large).',
            'Line 5: This end marker has 4 colons, but the block it would end (line 3) started with 3.',
            'Line 3: This block has no end marker. Add a line with ::: where it ends.',
        ], array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $this->codec->read(":::block\n:::\n::: block rich_text b x=Y\ntext\n::::", $document)->problems));
        $read = $this->codec->read("\\::: block rich_text b1\n\nWords.", $document);
        self::assertSame([false, [], [['html' => '<p>::: block rich_text b1</p><p>Words.</p>']]], [$read->marked, $read->problems, array_map(static fn (DocumentBlock $block): array => $block->data, $read->blocks)]);
    }

    public function testBlocksInsideBlocksNeedTheirPlaceAndAShorterFence(): void
    {
        $document = BlockDocument::open([], $this->types);
        $read = fn (string ...$lines): array => $this->problems($this->codec->read(implode("\n", $lines), $document));

        self::assertSame(['Line 2: A block inside another needs a shorter marker: this one has 4 colons, the block it is in 4.'], $read(':::: block columns', ':::: block rich_text', '@ columns.1', '::::'));
        self::assertSame(['Line 2: A Columns block has no place called “rows.1”.'], $read(':::: block columns', '@ rows.1', '::::'));
        self::assertSame(['Line 2, the new Text block: Say where this block goes in the block around it, with a line such as “@ columns.1” before it.'], $read(':::: block columns', '::: block rich_text', ':::', '::::'));
        self::assertSame(['Line 2: A block can’t start inside this one: only blocks that hold blocks, such as columns, can. End this block with its end marker first.'], $read('::: block rich_text', '::: block image', ':::'));
        self::assertSame(['Line 2, the new Columns block: This line isn’t a field of the block. Write fields as “name: value”, one on each line.'], $read(':::: block columns', 'stray text', '@ columns.1', '::::'));
        $blocks = $this->codec->read(":::: block columns\n@ columns.1\n::: block rich_text\nA\n:::\n@ columns.2.blocks\n::::", $document)->blocks;
        self::assertSame(['columns.1', 'columns.2.blocks'], array_keys($blocks[0]->places));
    }

    public function testDeepNestingIsReadQuickly(): void
    {
        $document = BlockDocument::open([], $this->types);
        $start = hrtime(true);
        $read = $this->codec->read("::: block rich_text\n" . str_repeat('> ', 50_000) . "deep\n\n" . str_repeat('- ', 50_000) . "deep\n:::", $document);

        self::assertLessThan(2_000, (hrtime(true) - $start) / 1e6, 'milliseconds');
        self::assertSame([], $read->problems);
        self::assertStringContainsString('deep', (string) json_encode($read->blocks[0]->data));
    }

    public function testHeadingBlocksAreOneLineOrTheirFields(): void
    {
        $document = BlockDocument::open([], $this->types);
        $read = $this->codec->read("::: block heading\n#### A **bold** heading\n:::\n\n::: block heading\ntext: Written as fields\nlevel: 5\n:::", $document);

        self::assertSame([['text' => 'A bold heading', 'level' => 4], ['text' => 'Written as fields', 'level' => 5]], array_map(static fn (DocumentBlock $block): array => $block->data, $read->blocks));
        self::assertSame(['Line 2, the new Heading block: a heading is plain text, so its formatting was taken out.'], array_map(strval(...), $read->removed));
        self::assertSame("::: block heading b1\ntext:  \nlevel: 9\n:::", $this->codec->write(BlockDocument::open([['type' => 'heading', 'version' => 1, 'data' => ['text' => ' ', 'level' => 9]]], $this->types)));
    }

    public function testCellsAndTextThatMarkdownCantWriteStayHtml(): void
    {
        $text = new MarkdownText();

        self::assertSame('<b>bold</b> <code>a|b</code> <span lang="fr">*oui*</span>', $text->writeInline('<b>bold</b> <code>a|b</code> <span lang="fr">*oui*</span>') === '<b>bold</b> <code>a\|b</code> <span lang="fr">\*oui\*</span>' ? '<b>bold</b> <code>a|b</code> <span lang="fr">*oui*</span>' : $text->writeInline('<b>bold</b> <code>a|b</code> <span lang="fr">*oui*</span>'));
        self::assertSame('a<strong>(b)</strong>c', $text->readInline($text->writeInline('a<strong>(b)</strong>c'), 1)[0], 'emphasis Markdown can’t write between letters stays HTML');
        self::assertSame("<div class=\"x\">\n&#58;::\n</div>", $text->write("<div class=\"x\">\n:::\n\n</div>"));
        self::assertSame('`` ` `` and `` `x` ``', $text->write('<code>`</code> and <code>`x`</code>'));
        self::assertSame(['a<br>b', []], $text->readInline('a<br>b', 1));
        self::assertSame(['list<br>more', ['Line 1: only text, emphasis, links and code can go in a table cell; the rest was taken out with its text kept.']], [$text->readInline("- list\n\nmore", 1)[0], array_map(strval(...), $text->readInline("- list\n\nmore", 1)[1])]);
    }

    public function testWhatIsLeftAsHtmlOrTakenOut(): void
    {
        $text = new MarkdownText();

        self::assertSame('<ul><li class="x">A</li></ul>', $text->write('<ul><li class="x">A</li></ul>'), 'a list Markdown can’t write');
        self::assertSame('A <br class="x"> B', $text->write('<p>A <br class="x"> B</p>'));
        self::assertSame(['one two', ['Line 1: only text, emphasis, links and code can go in a table cell; the rest was taken out with its text kept.']], [$text->readInline("- one\n  two", 1)[0], array_map(strval(...), $text->readInline("- one\n  two", 1)[1])]);
        $read = $this->codec->read("::: block table\ncaption: No rows yet\n:::", BlockDocument::open([], $this->types));
        self::assertSame([['caption' => 'No rows yet']], array_map(static fn (DocumentBlock $block): array => $block->data, $read->blocks));
        self::assertSame("::: block table b1\ncaption: No rows yet\n:::", $this->codec->write(BlockDocument::open([['type' => 'table', 'version' => 1, 'data' => ['caption' => 'No rows yet']]], $this->types)));
    }

    /**
     * @return list<string>
     */
    private function problems(ReadDocument $read): array
    {
        return array_map(static fn (DocumentProblem $problem): string => (string) $problem->text(), $read->problems);
    }
}
