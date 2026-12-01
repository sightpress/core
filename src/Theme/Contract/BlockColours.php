<?php

declare(strict_types=1);

namespace SightPress\Core\Theme\Contract;

/**
 * Where a colour an editor can't choose freely (a brand's) may be used on the site's theme.
 */
interface BlockColours
{
    /**
     * The block backgrounds the colour is hard to see on (below 3:1, WCAG 1.4.11), each as the scheme and the
     * background: `light-base` (the page), `light-surface`, `light-muted`, `light-accent`, `dark-base` … A scheme
     * counts with and without more contrast.
     *
     * @param string $hex `#rrggbb`
     *
     * @return list<non-empty-string>
     */
    public function hardToSeeOn(string $hex): array;
}
