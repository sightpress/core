<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use SightPress\Core\Block\Html;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11yRule;
use SightPress\Module\Block\A11ySeverity;

/**
 * A table can be understood without seeing it (WCAG 1.3.1): it has a caption, every column has a heading, and with
 * row headings on every row's first cell has text. Links in cells have text that says where they go (shared with
 * {@see RichTextLinksRule}). Two columns with the same heading, or a single column (better as a list), are warnings.
 * The schema requires none of this, so an unfinished table saves as a draft, but the errors keep it from being
 * published.
 */
final readonly class TableRule implements A11yRule
{
    public function check(array $data): array
    {
        $issues = [];
        if (trim(Html::text($data, 'caption')) === '') {
            $issues[] = new A11yIssue('table.caption_missing', 'Give the table a caption: it is the table’s name, which screen readers read first.', A11ySeverity::Error, '/caption', ['1.3.1']);
        }

        $columns = Html::items($data, 'columns');
        $seen = [];
        foreach ($columns as $index => $column) {
            $heading = trim(Html::text($column, 'heading'));
            if ($heading === '') {
                $issues[] = new A11yIssue('table.heading_missing', 'A column has no heading. Give every column a heading, so each cell can be understood on its own.', A11ySeverity::Error, '/columns/' . $index . '/heading', ['1.3.1']);
                continue;
            }
            $key = mb_strtolower($heading);
            if (isset($seen[$key])) {
                $issues[] = new A11yIssue('table.heading_repeated', 'Two columns have the same heading. Give each column its own, so readers can tell them apart.', A11ySeverity::Warning, '/columns/' . $index . '/heading', ['1.3.1', '2.4.6']);
            }
            $seen[$key] = true;
        }
        if (count($columns) === 1) {
            $issues[] = new A11yIssue('table.single_column', 'This table has one column. A list is easier to read.', A11ySeverity::Warning, '/columns', ['1.3.1']);
        }

        $rowHeadings = ($data['row_headings'] ?? false) === true;
        foreach (Html::items($data, 'rows') as $row => $cells) {
            foreach (Html::items($cells, 'cells') as $column => $cell) {
                $html = Html::text($cell, 'html');
                $pointer = '/rows/' . $row . '/cells/' . $column . '/html';
                if ($column === 0 && $rowHeadings && trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) === '') {
                    $issues[] = new A11yIssue('table.row_heading_missing', 'A row has no heading. With row headings on, the first cell of each row is its heading: give it text, or turn row headings off.', A11ySeverity::Error, $pointer, ['1.3.1']);
                }
                $issues = [...$issues, ...RichTextLinksRule::issuesIn($html, $pointer, 'table')];
            }
        }

        return $issues;
    }
}
