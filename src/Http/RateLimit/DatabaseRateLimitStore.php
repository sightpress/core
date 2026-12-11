<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;

/**
 * Counts in the site's `rate_limit` table (`cache.store` = `database`), so every server shares them. A hit is one
 * `UPDATE … SET hits = hits + n`, which the database applies one at a time, or the first row of a window; two servers
 * making the same first row at once is caught, and the loser adds to the winner's row.
 */
final readonly class DatabaseRateLimitStore implements RateLimitStore
{
    public const string TABLE = 'rate_limit';

    public function __construct(private Connection $connection)
    {
    }

    public function hit(string $key, int $window, int $tokens, int $ttl): array
    {
        if ($this->add($key, $window, $tokens) === 0) {
            try {
                // In a savepoint when the caller has a transaction open, so a lost race doesn't spoil it.
                $this->connection->transactional(fn (Connection $connection): int|string => $connection->insert(self::TABLE, [
                    'limit_key' => $key,
                    'window_start' => $window,
                    'hits' => max(0, $tokens),
                    'expires_at' => time() + $ttl,
                ], ['window_start' => ParameterType::INTEGER, 'hits' => ParameterType::INTEGER, 'expires_at' => ParameterType::INTEGER]));
            } catch (UniqueConstraintViolationException) {
                $this->add($key, $window, $tokens);
            }
        }
        $rows = $this->connection->createQueryBuilder()
            ->select('window_start', 'hits')
            ->from(self::TABLE)
            ->where('limit_key = :key')
            ->andWhere('window_start IN (:windows)')
            ->setParameter('key', $key)
            ->setParameter('windows', [$window, $window - 1], ArrayParameterType::INTEGER)
            ->fetchAllKeyValue();
        $count = static fn (int $at): int => max(0, is_numeric($rows[$at] ?? null) ? (int) $rows[$at] : 0);

        return [$count($window), $count($window - 1)];
    }

    public function reset(string $key, int $window): void
    {
        $this->connection->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('limit_key = :key')
            ->setParameter('key', $key)
            ->executeStatement();
    }

    public function prune(int $now): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('expires_at < :now')
            ->setParameter('now', $now, ParameterType::INTEGER)
            ->executeStatement();
    }

    public function describe(): string
    {
        return 'in each site\'s database, shared by every server';
    }

    private function add(string $key, int $window, int $tokens): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('hits', 'hits + :tokens')
            ->where('limit_key = :key')
            ->andWhere('window_start = :window')
            ->setParameter('tokens', $tokens, ParameterType::INTEGER)
            ->setParameter('key', $key)
            ->setParameter('window', $window, ParameterType::INTEGER)
            ->executeStatement();
    }
}
