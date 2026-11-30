<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Module\Privacy\ConsentManager;
use SightPress\Module\Privacy\ConsentPurpose;

/**
 * Consent on the site. What signed-in people agree to in forms is kept in {@see ConsentRecords} (GD-7, ADR-0083), and
 * {@see ConsentChanged} tells the feature it is for, in the same transaction.
 *
 * Nobody is asked about cookies (D49): core sets only strictly necessary ones, so there is no banner, no choice to
 * remember and no cookie to remember it in. {@see allows()} is always "no", so a module's cookie that needs consent is
 * never set.
 */
final readonly class SiteConsent implements ConsentManager
{
    /** Longest version of a text, as the table keeps it. */
    private const int VERSION_LENGTH = 64;

    public function __construct(
        private PrivacyExtensions $extensions,
        private ConsentRecords $records,
        private Connection $connection,
        private EventDispatcherInterface $events,
    ) {
    }

    public function purposes(): array
    {
        return $this->extensions->consentPurposes();
    }

    public function allows(ServerRequestInterface $request, string $purpose): bool
    {
        return false;
    }

    public function hasConsented(int $userId, string $purpose): bool
    {
        return $this->records->stands($userId, $purpose);
    }

    public function record(int $userId, string $purpose, string $textVersion): void
    {
        if (!in_array($purpose, array_map(static fn (ConsentPurpose $known): string => $known->key, $this->purposes()), true)) {
            throw new InvalidArgumentException(sprintf('The consent for "%s" can\'t be kept: no module that is on registers this purpose.', $purpose));
        }
        if ($textVersion === '' || mb_strlen($textVersion) > self::VERSION_LENGTH) {
            throw new InvalidArgumentException(sprintf('The version of the text agreed to must have 1 to %d characters.', self::VERSION_LENGTH));
        }
        $this->connection->transactional(function () use ($userId, $purpose, $textVersion): void {
            if ($this->records->give($userId, $purpose, $textVersion)) {
                $this->events->dispatch(new ConsentChanged($userId, $purpose, true));
            }
        });
    }

    public function withdraw(int $userId, string $purpose): void
    {
        $this->connection->transactional(function () use ($userId, $purpose): void {
            if ($this->records->withdraw($userId, $purpose)) {
                $this->events->dispatch(new ConsentChanged($userId, $purpose, false));
            }
        });
    }
}
