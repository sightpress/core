<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Maintenance;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;

/**
 * A site in maintenance (H-4.1, H-4.2): since when, and the message visitors see (null for the standard one).
 */
final readonly class MaintenanceState
{
    /**
     * @param non-empty-string|null $message
     */
    public function __construct(
        public DateTimeImmutable $since,
        public ?string $message = null,
    ) {
    }

    public function toJson(): string
    {
        return json_encode(['since' => $this->since->format(DateTimeInterface::ATOM), 'message' => $this->message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The state stored by {@see toJson()}. Anything else still means the site is in maintenance (a flag that can't be
     * read must not let visitors in while an update runs): since the given time, with the standard message.
     */
    public static function fromJson(string $json, DateTimeImmutable $now): self
    {
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new self($now);
        }
        if (!is_array($data)) {
            return new self($now);
        }
        $since = is_string($data['since'] ?? null) ? DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $data['since']) : false;
        $message = is_string($data['message'] ?? null) && trim($data['message']) !== '' ? $data['message'] : null;

        return new self($since === false ? $now : $since, $message);
    }
}
