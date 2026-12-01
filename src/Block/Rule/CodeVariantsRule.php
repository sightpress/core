<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Html;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11yRule;
use SightPress\Module\Block\A11ySeverity;

/**
 * The versions of a code block can be told apart: no two have the same name (WCAG 2.4.6), and among several each
 * names its language.
 */
final readonly class CodeVariantsRule implements A11yRule
{
    public function __construct(private CodeLanguageCatalogue $languages)
    {
    }

    public function check(array $data): array
    {
        $issues = [];
        $seen = [];
        $variants = Html::items($data, 'variants');
        foreach ($variants as $index => $variant) {
            $language = Html::text($variant, 'language');
            $label = trim(Html::text($variant, 'label'));
            $label = mb_strtolower($label === '' ? ($this->languages->get($language)->label ?? $language) : $label);
            if (isset($seen[$label])) {
                $issues[] = new A11yIssue('code.label_repeated', 'Two versions have the same name. Give each its own, for example "PHP 8" and "PHP 7".', A11ySeverity::Error, '/variants/' . $index . '/label', ['2.4.6']);
            }
            $seen[$label] = true;
            if ($language === CodeLanguages::PLAIN && count($variants) > 1) {
                $issues[] = new A11yIssue('code.language_missing', 'Pick a language, so readers know what this is.', A11ySeverity::Warning, '/variants/' . $index . '/language', ['2.4.6']);
            }
        }

        return $issues;
    }
}
