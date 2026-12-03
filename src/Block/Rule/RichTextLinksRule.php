<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use Dom\HTMLDocument;
use SightPress\Core\Block\Html;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11yRule;
use SightPress\Module\Block\A11ySeverity;

/**
 * Every link in rich text has text (WCAG 2.4.4, 4.1.2), and that text says where it goes. Other rules check links
 * with {@see issuesIn()} under their own name, such as a table's cells (`table.link_empty`).
 */
final readonly class RichTextLinksRule implements A11yRule
{
    /**
     * @param string|null $list  data key of the list whose items hold the rich text; null when the data itself does
     * @param string      $field data key of the rich text
     */
    public function __construct(private ?string $list = null, private string $field = 'html')
    {
    }

    public function check(array $data): array
    {
        if ($this->list === null) {
            return self::issuesIn(Html::text($data, $this->field), '/' . $this->field);
        }
        $issues = [];
        foreach (Html::items($data, $this->list) as $index => $item) {
            $issues = [...$issues, ...self::issuesIn(Html::text($item, $this->field), '/' . $this->list . '/' . $index . '/' . $this->field)];
        }

        return $issues;
    }

    /**
     * The links of one piece of rich text without text (an error) or with text that doesn't say where they go (a
     * warning), reported as `<rule>.link_empty` and `<rule>.link_vague`.
     *
     * @param string $rule the name the issues are reported under, such as `rich_text` or `table`
     *
     * @return list<A11yIssue>
     */
    public static function issuesIn(string $html, string $pointer, string $rule = 'rich_text'): array
    {
        if (!str_contains($html, '<a')) {
            return [];
        }
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $empty = 0;
        $vague = [];
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $text = trim((string) $link->textContent);
            if ($text === '') {
                ++$empty;
            } elseif (LinkText::isVague($text)) {
                $vague[] = $text;
            }
        }

        $issues = [];
        if ($empty > 0) {
            $issues[] = new A11yIssue($rule . '.link_empty', $empty === 1 ? 'A link has no text. Give every link text that says where it goes.' : 'Some links have no text. Give every link text that says where it goes.', A11ySeverity::Error, $pointer, ['2.4.4', '4.1.2']);
        }
        if ($vague !== []) {
            $issues[] = new A11yIssue($rule . '.link_vague', 'Some links don’t say where they go, such as “click here” or “read more”. Say where each link goes.', A11ySeverity::Warning, $pointer, ['2.4.4']);
        }

        return $issues;
    }
}
