<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use Dom\HTMLDocument;
use SightPress\Core\Block\Html;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11yRule;
use SightPress\Module\Block\A11ySeverity;

/**
 * Every link in rich text has text (WCAG 2.4.4, 4.1.2), and that text says where it goes.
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
            return self::issues(Html::text($data, $this->field), '/' . $this->field);
        }
        $issues = [];
        foreach (Html::items($data, $this->list) as $index => $item) {
            $issues = [...$issues, ...self::issues(Html::text($item, $this->field), '/' . $this->list . '/' . $index . '/' . $this->field)];
        }

        return $issues;
    }

    /**
     * @return list<A11yIssue>
     */
    private static function issues(string $html, string $pointer): array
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
            $issues[] = new A11yIssue('rich_text.link_empty', $empty === 1 ? 'A link has no text. Give every link text that says where it goes.' : 'Some links have no text. Give every link text that says where it goes.', A11ySeverity::Error, $pointer, ['2.4.4', '4.1.2']);
        }
        if ($vague !== []) {
            $issues[] = new A11yIssue('rich_text.link_vague', 'Some links don’t say where they go, such as “click here” or “read more”. Say where each link goes.', A11ySeverity::Warning, $pointer, ['2.4.4']);
        }

        return $issues;
    }
}
