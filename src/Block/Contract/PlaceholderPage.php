<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

use DateTimeImmutable;

/**
 * The page placeholders are filled in for. `viewerId` is the account reading it, and is only given for the HTML of a
 * members-only page shown to someone signed in: without it nothing personal is ever filled in.
 */
final readonly class PlaceholderPage
{
    public function __construct(
        public string $title,
        public ?DateTimeImmutable $updatedAt = null,
        public ?int $viewerId = null,
    ) {
    }
}
