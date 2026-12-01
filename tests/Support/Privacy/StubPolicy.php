<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Privacy;

use SightPress\Core\Page\Contract\StarterPolicy;

/**
 * A Privacy Policy that only says which language and contact page it was asked for.
 */
final class StubPolicy implements StarterPolicy
{
    public int $written = 0;

    public function html(string $locale, string $contact): string
    {
        return sprintf('<p>Policy in %s. <a href="%s">Contact</a></p>', $locale, $contact);
    }

    public function written(): void
    {
        ++$this->written;
    }
}
