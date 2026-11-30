<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use DateTimeImmutable;

/**
 * One erased account in the erasure log: never who it was.
 */
final readonly class ErasureEntry
{
    public function __construct(
        public int $userId,
        public string $emailHash,
        public string $keyId,
        public DateTimeImmutable $erasedAt,
    ) {
    }
}
