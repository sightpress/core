<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SightPress\Core\Infrastructure\Privacy\Row;
use SightPress\Core\User\Contract\Accounts;

/**
 * Erases again whoever was erased after the backup that was just restored (GD-4). An account is theirs when it has the
 * same number, was made before that erasure and has the same address. One with another address (the person changed it
 * after the backup, or the list is of another site), or whose hash has another key, is left for the operator to decide.
 */
final readonly class ReapplyErasures
{
    public function __construct(
        private ErasureLog $log,
        private ErasureKey $key,
        private Erasures $erasures,
        private Accounts $accounts,
        private Connection $connection,
    ) {
    }

    /**
     * @param bool $uncertain erase those whose address can't be compared or differs too
     *
     * @return array{erased: list<int>, uncertain: list<int>, refused: list<int>}
     */
    public function run(?string $copy, bool $uncertain, DateTimeImmutable $now): array
    {
        $result = ['erased' => [], 'uncertain' => [], 'refused' => []];
        $entries = $this->log->entries($copy);
        $ours = [];
        foreach ($entries as $entry) {
            $account = $this->accounts->findAccount($entry->userId);
            // The hashes are compared with hash_equals(); a key's id is no secret.
            /** @psalm-suppress TaintedInput */
            $same = $account !== null && hash_equals($entry->emailHash, $this->key->hash($account->email())) && $entry->keyId === $this->key->id();
            if ($account === null || $account->isFormerUser()) {
                $ours[] = $entry;
                continue;
            }
            if ($this->madeAt($entry->userId) >= $entry->erasedAt) {
                // Someone new, who got the number because the restored database gave it out again.
                continue;
            }
            if (!$same && !$uncertain) {
                $result['uncertain'][] = $entry->userId;
                continue;
            }
            $ours[] = $entry;
            try {
                $result[$this->erasures->reapply($entry->userId, $now) ? 'erased' : 'refused'][] = $entry->userId;
            } catch (ErasureRefused) {
                $result['refused'][] = $entry->userId;
            }
        }
        $this->log->restore($ours);
        $this->log->writeFile();

        return $result;
    }

    private function madeAt(int $userId): DateTimeImmutable
    {
        $made = $this->connection->createQueryBuilder()->select('created_at')->from('users')->where('id = :id')->setParameter('id', $userId)->fetchOne();

        return new DateTimeImmutable(Row::text($made) ?? '@0', new \DateTimeZone('UTC'));
    }
}
