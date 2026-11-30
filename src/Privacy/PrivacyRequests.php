<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Infrastructure\Privacy\Row;

/**
 * The `privacy_request` table (GD-3, GD-4): requests are claimed with a conditional update, so two `schedule:run`s
 * never work on the same one.
 */
final readonly class PrivacyRequests
{
    public const string TABLE = 'privacy_request';

    /** A run that started this long ago and never finished is given up, so the request can be made again. */
    public const string STALE = '-1 hour';

    public function __construct(private Connection $connection)
    {
    }

    public function add(string $kind, int $userId, ?int $requestedBy, DateTimeImmutable $now, ?DateTimeImmutable $due = null, bool $wasActive = false): PrivacyRequest
    {
        $this->connection->insert(self::TABLE, [
            'kind' => $kind,
            'user_id' => $userId,
            'requested_by' => $requestedBy,
            'status' => PrivacyRequest::PENDING,
            'requested_at' => $now,
            'due_at' => $due ?? $now,
            'was_active' => $wasActive,
        ], ['was_active' => Types::BOOLEAN, 'requested_at' => Types::DATETIME_IMMUTABLE, 'due_at' => Types::DATETIME_IMMUTABLE]);

        return $this->find(Row::int($this->connection->lastInsertId())) ?? throw new \LogicException('The privacy request was not stored.');
    }

    public function find(int $id): ?PrivacyRequest
    {
        $row = $this->connection->createQueryBuilder()->select('*')->from(self::TABLE)->where('id = :id')->setParameter('id', $id)->fetchAssociative();

        return $row === false ? null : $this->request($row);
    }

    /**
     * The newest request of a kind for the person, made by `$requestedBy`.
     */
    public function latest(string $kind, int $userId, ?int $requestedBy): ?PrivacyRequest
    {
        $query = $this->connection->createQueryBuilder()->select('*')->from(self::TABLE)
            ->where('kind = :kind')->andWhere('user_id = :user')
            ->orderBy('id', 'DESC')->setMaxResults(1)
            ->setParameter('kind', $kind)->setParameter('user', $userId);
        if ($requestedBy === null) {
            $query->andWhere('requested_by IS NULL');
        } else {
            $query->andWhere('requested_by = :by')->setParameter('by', $requestedBy);
        }
        $row = $query->fetchAssociative();

        return $row === false ? null : $this->request($row);
    }

    /**
     * @return list<PrivacyRequest> every request about the person, oldest first
     */
    public function ofUser(int $userId): array
    {
        return array_values(array_map($this->request(...), $this->connection->createQueryBuilder()->select('*')->from(self::TABLE)
            ->where('user_id = :user')->orderBy('id')->setParameter('user', $userId)->fetchAllAssociative()));
    }

    /**
     * Takes the next due request of a kind, so no other run takes it too. What a run left unfinished is given up first
     * (an export can be asked for again) or, for an erasure, done again.
     */
    public function claim(string $kind, DateTimeImmutable $now): ?PrivacyRequest
    {
        $this->connection->createQueryBuilder()->update(self::TABLE)
            ->set('status', ':failed')->set('finished_at', ':now')
            ->where('status = :working')->andWhere('started_at < :stale')->andWhere('kind = :kind')
            ->setParameter('kind', $kind)->setParameter('failed', $kind === PrivacyRequest::ERASURE ? PrivacyRequest::PENDING : PrivacyRequest::FAILED)->setParameter('working', PrivacyRequest::WORKING)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)->setParameter('stale', $now->modify(self::STALE), Types::DATETIME_IMMUTABLE)
            ->executeStatement();
        $ids = $this->connection->createQueryBuilder()->select('id')->from(self::TABLE)
            ->where('kind = :kind')->andWhere('status = :pending')->andWhere('due_at <= :now')
            ->orderBy('due_at')->addOrderBy('id')->setMaxResults(5)
            ->setParameter('kind', $kind)->setParameter('pending', PrivacyRequest::PENDING)->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->fetchFirstColumn();
        foreach ($ids as $id) {
            if ($this->start(Row::int($id), $now)) {
                return $this->find(Row::int($id));
            }
        }

        return null;
    }

    /**
     * Takes one waiting request; false when another run has it.
     */
    public function start(int $id, DateTimeImmutable $now): bool
    {
        return (int) $this->connection->createQueryBuilder()->update(self::TABLE)
            ->set('status', ':working')->set('started_at', ':now')
            ->where('id = :id')->andWhere('status = :pending')
            ->setParameter('working', PrivacyRequest::WORKING)->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)->setParameter('pending', PrivacyRequest::PENDING)
            ->executeStatement() === 1;
    }

    /**
     * Puts a request that couldn't be done back, for a later run.
     */
    public function postpone(int $id, DateTimeImmutable $due): void
    {
        $this->connection->update(self::TABLE, ['status' => PrivacyRequest::PENDING, 'due_at' => $due], ['id' => $id], ['due_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function finish(int $id, string $status, DateTimeImmutable $now, ?string $file = null, ?DateTimeImmutable $expires = null): void
    {
        $this->connection->update(self::TABLE, [
            'status' => $status,
            'finished_at' => $now,
            'file_path' => $file,
            'expires_at' => $expires,
        ], ['id' => $id], ['finished_at' => Types::DATETIME_IMMUTABLE, 'expires_at' => Types::DATETIME_IMMUTABLE]);
    }

    /**
     * Marks a pending request cancelled; true when there was one.
     */
    public function cancel(int $id, DateTimeImmutable $now): bool
    {
        return $this->connection->update(self::TABLE, ['status' => PrivacyRequest::CANCELLED, 'finished_at' => $now], ['id' => $id, 'status' => PrivacyRequest::PENDING], ['finished_at' => Types::DATETIME_IMMUTABLE]) === 1;
    }

    /**
     * @return list<PrivacyRequest> ready exports whose file expired
     */
    public function expiredExports(DateTimeImmutable $now): array
    {
        return array_values(array_map($this->request(...), $this->connection->createQueryBuilder()->select('*')->from(self::TABLE)
            ->where('kind = :kind')->andWhere('file_path IS NOT NULL')->andWhere('expires_at <= :now')
            ->setParameter('kind', PrivacyRequest::EXPORT)->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->fetchAllAssociative()));
    }

    public function expireNow(int $id, DateTimeImmutable $now): void
    {
        $this->connection->update(self::TABLE, ['expires_at' => $now], ['id' => $id], ['expires_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function forgetFile(int $id): void
    {
        $this->connection->update(self::TABLE, ['file_path' => null], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->connection->delete(self::TABLE, ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function request(array $row): PrivacyRequest
    {
        $date = function (mixed $value): ?DateTimeImmutable {
            $date = $value === null ? null : $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

            return $date instanceof DateTimeImmutable ? $date : null;
        };

        return new PrivacyRequest(
            Row::int($row['id']),
            Row::text($row['kind']) ?? '',
            Row::int($row['user_id']),
            $row['requested_by'] === null ? null : Row::int($row['requested_by']),
            Row::text($row['status']) ?? '',
            $date($row['requested_at']) ?? new DateTimeImmutable('@0'),
            $date($row['due_at']) ?? new DateTimeImmutable('@0'),
            $date($row['finished_at']),
            Row::text($row['file_path']),
            $date($row['expires_at']),
            (bool) $row['was_active'],
        );
    }
}
