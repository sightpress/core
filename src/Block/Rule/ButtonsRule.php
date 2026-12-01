<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use SightPress\Core\Block\Html;
use SightPress\Core\Block\Type\ButtonList;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11yRule;
use SightPress\Module\Block\A11ySeverity;

/**
 * The buttons of a block: at most one is primary, so the main thing to do stands out, and each says where it goes
 * (WCAG 2.4.4).
 */
final class ButtonsRule implements A11yRule
{
    public function check(array $data): array
    {
        $issues = [];
        $primary = 0;
        foreach (Html::items($data, ButtonList::KEY) as $index => $button) {
            $at = '/' . ButtonList::KEY . '/' . $index;
            if (($button['style'] ?? null) === 'primary' && ++$primary === 2) {
                $issues[] = new A11yIssue('buttons.several_primary', 'Only one button can be primary. Make the others secondary, so the main thing to do stands out.', A11ySeverity::Error, $at . '/style', ['1.3.1']);
            }
            if (LinkText::isVague(Html::text($button, 'text'))) {
                $issues[] = new A11yIssue('buttons.text_vague', 'Say where the link goes, for example "Read the annual report" instead of "Read more".', A11ySeverity::Warning, $at . '/text', ['2.4.4']);
            }
        }

        return $issues;
    }
}
