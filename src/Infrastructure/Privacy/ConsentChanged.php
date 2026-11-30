<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

/**
 * Consent was given or withdrawn through the {@see SiteConsent consent manager}: dispatched inside its transaction, so
 * a feature that keeps a copy of the choice (text messages do, on the account) changes it at the same moment or not
 * at all.
 */
final readonly class ConsentChanged
{
    public function __construct(
        public int $userId,
        public string $purpose,
        public bool $given,
    ) {
    }
}
