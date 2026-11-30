<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Exception;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use SightPress\Core\Infrastructure\Privacy\ExportedDate;
use SightPress\Core\Infrastructure\Privacy\Row;

/**
 * Which accounts were erased (GD-4, ADR-0084): the account's id and a keyed hash of its address. Kept in the
 * `erasure_log` table and, because restoring an older backup of the database takes the newest rows away, in a file in
 * the site's storage too. Both are read together.
 */
final readonly class ErasureLog
{
    public const string TABLE = 'erasure_log';

    public const string FILE = 'privacy/erasures.jsonl';

    public function __construct(
        private Connection $connection,
        private FilesystemOperator $storage,
        private ErasureKey $key,
        private LoggerInterface $logger,
    ) {
    }

    public function add(int $userId, string $email, DateTimeImmutable $now): void
    {
        $this->connection->insert(self::TABLE, [
            'user_id' => $userId,
            'email_hash' => $this->key->hash($email),
            'key_id' => $this->key->id(),
            'erased_at' => $now,
        ], ['erased_at' => Types::DATETIME_IMMUTABLE]);
    }

    /**
     * Writes the file again from the table and what the file already has. A storage that doesn't answer is only
     * logged: the next erasure writes it all again.
     */
    public function writeFile(): void
    {
        try {
            $lines = array_map(static fn (ErasureEntry $entry): string => (string) json_encode([
                'user_id' => $entry->userId,
                'email_hash' => $entry->emailHash,
                'key_id' => $entry->keyId,
                'erased_at' => ExportedDate::of($entry->erasedAt),
            ]), $this->merge([...$this->inTable(), ...$this->inFile()]));
            $this->storage->write(self::FILE, implode("\n", $lines) . "\n");
        } catch (FilesystemException $exception) {
            $this->logger->error('The list of erased accounts could not be written to the site’s storage: {reason}', ['reason' => $exception->getMessage()]);
        }
    }

    /**
     * @param string|null $copy a copy of the file kept elsewhere, when the storage was restored too
     *
     * @return list<ErasureEntry> oldest first
     *
     * @throws FilesystemException
     */
    public function entries(?string $copy = null): array
    {
        return $this->merge([...$this->inTable(), ...$this->inFile(), ...($copy === null ? [] : self::parse($copy))]);
    }

    /**
     * How many rows have a key that isn't the one in use: they can't be compared with an address any more.
     */
    public function withUnknownKey(): int
    {
        return Row::int($this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('key_id <> :id')
            ->setParameter('id', $this->key->id())
            ->fetchOne());
    }

    /**
     * Puts back what the table lost when an older backup was restored.
     *
     * @param list<ErasureEntry> $entries
     */
    public function restore(array $entries): void
    {
        $known = array_map(self::identity(...), $this->inTable());
        foreach ($entries as $entry) {
            if (!in_array(self::identity($entry), $known, true)) {
                $this->connection->insert(self::TABLE, ['user_id' => $entry->userId, 'email_hash' => $entry->emailHash, 'key_id' => $entry->keyId, 'erased_at' => $entry->erasedAt], ['erased_at' => Types::DATETIME_IMMUTABLE]);
            }
        }
    }

    /**
     * @return list<ErasureEntry>
     */
    private function inTable(): array
    {
        $entries = [];
        foreach ($this->connection->createQueryBuilder()->select('*')->from(self::TABLE)->fetchAllAssociative() as $row) {
            $entry = self::entry($row);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @return list<ErasureEntry>
     *
     * @throws FilesystemException
     */
    private function inFile(): array
    {
        return $this->storage->fileExists(self::FILE) ? self::parse($this->storage->read(self::FILE)) : [];
    }

    /**
     * @return list<ErasureEntry>
     */
    private static function parse(string $lines): array
    {
        $entries = [];
        foreach (explode("\n", $lines) as $line) {
            $row = json_decode($line, true);
            $entry = is_array($row) ? self::entry($row) : null;
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<mixed> $row
     */
    private static function entry(array $row): ?ErasureEntry
    {
        $hash = Row::text($row['email_hash'] ?? null) ?? '';
        $key = Row::text($row['key_id'] ?? null) ?? '';
        $user = Row::int($row['user_id'] ?? null);
        if ($user < 1 || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1 || preg_match('/^[0-9a-f]{16}$/', $key) !== 1) {
            return null;
        }
        try {
            return new ErasureEntry($user, $hash, $key, new DateTimeImmutable(Row::text($row['erased_at'] ?? null) ?? '', new DateTimeZone('UTC')));
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param list<ErasureEntry> $entries
     *
     * @return list<ErasureEntry> each once, oldest first
     */
    private function merge(array $entries): array
    {
        $merged = [];
        foreach ($entries as $entry) {
            $merged[self::identity($entry)] = $entry;
        }
        usort($merged, static fn (ErasureEntry $a, ErasureEntry $b): int => [$a->erasedAt, $a->userId] <=> [$b->erasedAt, $b->userId]);

        return $merged;
    }

    private static function identity(ErasureEntry $entry): string
    {
        return $entry->userId . '|' . $entry->emailHash . '|' . $entry->keyId;
    }
}
