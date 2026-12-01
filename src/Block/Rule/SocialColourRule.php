<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use SightPress\Core\Block\Social\SocialLinks;
use SightPress\Core\Theme\Contract\BlockColours;
use SightPress\Module\Block\A11yIssue;
use SightPress\Module\Block\A11yRule;
use SightPress\Module\Block\A11ySeverity;

/**
 * Tells the editor when a brand colour is hard to see on the page (WCAG 1.4.11), so its icon is drawn in the text
 * colour there.
 */
final readonly class SocialColourRule implements A11yRule
{
    public function __construct(private SocialLinks $links, private BlockColours $colours)
    {
    }

    public function check(array $data): array
    {
        if (($data['colour'] ?? null) !== 'brand') {
            return [];
        }
        foreach ($this->links->links($data) as $link) {
            $colour = $link['icon']?->brandColour;
            if ($colour !== null && array_intersect($this->colours->hardToSeeOn($colour), ['light-base', 'dark-base']) !== []) {
                return [new A11yIssue('social_links.brand_colour', 'Some brand colours are hard to see on this site’s background, so those icons are shown in the text colour there. Choose badges to keep every brand colour.', A11ySeverity::Warning, '/colour', ['1.4.11'])];
            }
        }

        return [];
    }
}
