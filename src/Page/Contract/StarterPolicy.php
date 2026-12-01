<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Contract;

/**
 * The text of the Privacy Policy, from what the site really keeps (GD-5); the starter Privacy page is written with it.
 */
interface StarterPolicy
{
    /**
     * @param string $contact address of the contact page in the language
     *
     * @return string HTML a rich text block may keep, its headings starting at h2
     */
    public function html(string $locale, string $contact): string;

    /**
     * The page now has the text: from here on, what changes is what the owner is told about.
     */
    public function written(): void;
}
