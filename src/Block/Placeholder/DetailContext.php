<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Placeholder;

use SightPress\Module\Placeholder\PlaceholderContext;

/**
 * Where a module's placeholder is filled in. A module only gets the reader's account for a personal one.
 */
final readonly class DetailContext implements PlaceholderContext
{
    public function __construct(private string $locale, private ?int $viewerId)
    {
    }

    public function locale(): string
    {
        return $this->locale === '' ? 'en-GB' : $this->locale;
    }

    public function viewerId(): ?int
    {
        return $this->viewerId;
    }
}
