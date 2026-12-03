<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Html;
use SightPress\Core\Block\Rule\LinkText;
use SightPress\Core\Block\Rule\RichTextLinksRule;
use SightPress\Core\Block\Rule\TableRule;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11ySeverity;

#[CoversClass(TableRule::class)]
#[UsesClass(Html::class)]
#[UsesClass(LinkText::class)]
#[UsesClass(RichTextLinksRule::class)]
final class TableRuleTest extends TestCase
{
    public function testAcceptsAFinishedTable(): void
    {
        self::assertSame([], new TableRule()->check([
            'caption' => 'Opening hours',
            'row_headings' => true,
            'columns' => [['heading' => 'Day'], ['heading' => 'Opens']],
            'rows' => [['cells' => [['html' => 'Monday'], ['html' => '<a href="/hours">Monday’s hours</a>']]], ['cells' => [['html' => '<em>Sunday</em>'], []]]],
        ]));
    }

    public function testAnUnfinishedTableHasErrorsThatKeepItFromBeingPublished(): void
    {
        $issues = new TableRule()->check([
            'caption' => ' ',
            'row_headings' => true,
            'columns' => [['heading' => 'Day'], [], ['heading' => 'day'], ['heading' => 'Day']],
            'rows' => [
                ['cells' => [['html' => '<strong> </strong>'], ['html' => '<a href="/a"></a>'], ['html' => '<a href="/b">click here</a>'], []]],
                ['cells' => [['html' => 'Monday'], [], [], []]],
            ],
        ]);

        self::assertSame([
            ['table.caption_missing', A11ySeverity::Error, '/caption', ['1.3.1']],
            ['table.heading_missing', A11ySeverity::Error, '/columns/1/heading', ['1.3.1']],
            ['table.heading_repeated', A11ySeverity::Warning, '/columns/2/heading', ['1.3.1', '2.4.6']],
            ['table.heading_repeated', A11ySeverity::Warning, '/columns/3/heading', ['1.3.1', '2.4.6']],
            ['table.row_heading_missing', A11ySeverity::Error, '/rows/0/cells/0/html', ['1.3.1']],
            ['table.link_empty', A11ySeverity::Error, '/rows/0/cells/1/html', ['2.4.4', '4.1.2']],
            ['table.link_vague', A11ySeverity::Warning, '/rows/0/cells/2/html', ['2.4.4']],
        ], array_map(static fn (A11yIssue $issue): array => [$issue->rule, $issue->severity, $issue->field, $issue->wcag], $issues));
        self::assertSame('Give the table a caption: it is the table’s name, which screen readers read first.', $issues[0]->message);
        self::assertSame('A row has no heading. With row headings on, the first cell of each row is its heading: give it text, or turn row headings off.', $issues[4]->message);
    }

    public function testAnEmptyFirstCellIsFineWithoutRowHeadingsAndOneColumnIsAWarning(): void
    {
        $issues = new TableRule()->check(['caption' => 'Names', 'columns' => [['heading' => 'Name']], 'rows' => [['cells' => [[]]]]]);

        self::assertSame([['table.single_column', A11ySeverity::Warning, '/columns']], array_map(static fn (A11yIssue $issue): array => [$issue->rule, $issue->severity, $issue->field], $issues));
        self::assertSame('This table has one column. A list is easier to read.', $issues[0]->message);
    }
}
