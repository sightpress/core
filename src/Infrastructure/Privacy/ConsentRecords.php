<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use SightPress\Core\Infrastructure\Clock\SystemClock;

/**
 * The consent people gave on the site (`consent_record`, GD-7, ADR-0083): what, the version of the text they were
 * shown, when, and when they withdrew it. A row is never changed except to set when it was withdrawn, so it stays the
 * proof of what was agreed to; agreeing to a newer text adds a row.
 */
final readonly class ConsentRecords
{
    public const string TABLE = 'consent_record';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock = new SystemClock(),
    ) {
    }

    /**
     * Stores that the person agreed to this version of the text; nothing changes when that consent already stands.
     *
     * @return bool whether a record was added
     */
    public function give(int $userId, string $purpose, string $textVersion): bool
    {
        foreach ($this->of($userId) as $entry) {
            if ($entry->purpose === $purpose && $entry->textVersion === $textVersion && $entry->withdrawnAt === null) {
                return false;
            }
        }
        $this->connection->insert(self::TABLE, [
            'user_id' => $userId,
            'purpose' => $purpose,
            'text_version' => $textVersion,
            'given_at' => $this->clock->now(),
        ], ['given_at' => Types::DATETIME_IMMUTABLE]);

        return true;
    }

    /**
     * @return bool whether consent stood until now
     */
    public function withdraw(int $userId, string $purpose): bool
    {
        return $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('withdrawn_at', ':now')
            ->where('user_id = :user')
            ->andWhere('purpose = :purpose')
            ->andWhere('withdrawn_at IS NULL')
            ->setParameter('now', $this->clock->now(), Types::DATETIME_IMMUTABLE)
            ->setParameter('user', $userId)
            ->setParameter('purpose', $purpose)
            ->executeStatement() > 0;
    }

    public function stands(int $userId, string $purpose): bool
    {
        foreach ($this->of($userId) as $entry) {
            if ($entry->purpose === $purpose && $entry->withdrawnAt === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ConsentEntry> newest first
     */
    public function of(int $userId): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('purpose', 'text_version', 'given_at', 'withdrawn_at')
            ->from(self::TABLE)
            ->where('user_id = :user')
            ->orderBy('given_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setParameter('user', $userId)
            ->fetchAllAssociative();

        return array_values(array_map(static function (array $row): ConsentEntry {
            $withdrawn = Row::text($row['withdrawn_at']);

            return new ConsentEntry(
                Row::text($row['purpose']) ?? '',
                Row::text($row['text_version']) ?? '',
                new DateTimeImmutable(Row::text($row['given_at']) ?? '', new \DateTimeZone('UTC')),
                $withdrawn === null ? null : new DateTimeImmutable($withdrawn, new \DateTimeZone('UTC')),
            );
        }, $rows));
    }

    /**
     * @return int how many records were deleted
     */
    public function forget(int $userId): int
    {
        return (int) $this->connection->delete(self::TABLE, ['user_id' => $userId]);
    }
}
