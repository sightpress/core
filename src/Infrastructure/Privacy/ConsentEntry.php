<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

use DateTimeImmutable;

/**
 * One time a person agreed to something: what, the version of the text they were shown, when, and when they withdrew
 * it (null while it stands).
 */
final readonly class ConsentEntry
{
    public function __construct(
        public string $purpose,
        public string $textVersion,
        public DateTimeImmutable $givenAt,
        public ?DateTimeImmutable $withdrawnAt,
    ) {
    }
}
