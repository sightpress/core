<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy;

use DateTimeImmutable;

/**
 * A request for a person's data (`export`, GD-3) or to erase it (`erasure`, GD-4), from the `privacy_request` table.
 */
final readonly class PrivacyRequest
{
    public const string EXPORT = 'export';

    public const string ERASURE = 'erasure';

    /** Waits for `schedule:run`. */
    public const string PENDING = 'pending';

    /** A run is building or erasing it. */
    public const string WORKING = 'working';

    /** The export is ready to download, until it expires. */
    public const string READY = 'ready';

    /** The erasure is done. */
    public const string DONE = 'done';

    /** It went wrong; the person may ask again. */
    public const string FAILED = 'failed';

    /** The erasure was cancelled (the person signed in during the grace period). */
    public const string CANCELLED = 'cancelled';

    public function __construct(
        public int $id,
        public string $kind,
        public int $userId,
        public ?int $requestedBy,
        public string $status,
        public DateTimeImmutable $requestedAt,
        public DateTimeImmutable $dueAt,
        public ?DateTimeImmutable $finishedAt = null,
        public ?string $filePath = null,
        public ?DateTimeImmutable $expiresAt = null,
        public bool $wasActive = false,
    ) {
    }

    public function isOpen(DateTimeImmutable $now): bool
    {
        return in_array($this->status, [self::PENDING, self::WORKING], true)
            || ($this->status === self::READY && $this->expiresAt !== null && $this->expiresAt > $now);
    }

    public function isReady(DateTimeImmutable $now): bool
    {
        return $this->status === self::READY && $this->filePath !== null && $this->expiresAt !== null && $this->expiresAt > $now;
    }
}
