<?php

declare(strict_types=1);

namespace SightPress\Core\Search;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use JsonException;
use Psr\Clock\ClockInterface;
use SightPress\Core\Search\Analysis\TextAnalyzer;
use SightPress\Core\Search\Analysis\TextAnalyzers;
use SightPress\Core\Search\Analysis\Token;
use SightPress\Module\Search\SearchBackend;
use SightPress\Module\Search\SearchDocument;
use SightPress\Module\Search\SearchHit;
use SightPress\Module\Search\SearchIndexStatus;
use SightPress\Module\Search\SearchQuery;
use SightPress\Module\Search\SearchResults;
use SightPress\Module\Search\SearchVisibility;

/**
 * Core's search back-end (ADR-0011): an inverted index in the site database, written and read with the DBAL
 * QueryBuilder only, so it works the same on every supported database; analysis ({@see TextAnalyzer}) and scoring
 * ({@see Bm25f}) happen in PHP.
 *
 * A query uses at most {@see MAX_TERMS} words. Documents must have every word; when none has, those with any of them
 * are returned and the results say so. The last word also finds the longer words it starts ("accessib" finds
 * "accessibility"). Newer documents get a small boost. Only the query's locale is searched, and members-only
 * documents only for queries that may see them.
 */
final readonly class DatabaseSearchBackend implements SearchBackend
{
    public const string DOCUMENTS = 'search_document';
    public const string POSTINGS = 'search_posting';
    public const string WORDS = 'search_word';

    /** Most words of a query that are searched for; the rest are left out. */
    public const int MAX_TERMS = 10;

    /** Longest text kept from a document's body, in characters. */
    public const int MAX_BODY_LENGTH = 100_000;

    /** Most postings read for one query, so a very common word can't make a search slow. */
    public const int MAX_CANDIDATES = 50_000;

    /** Most longer words the last word of a query stands for. */
    public const int MAX_PREFIX_TERMS = 50;

    /** Most matched words given with each hit, for extracts. */
    public const int MAX_MATCHED_WORDS = 20;

    /** How much newer documents count more: up to 10 %, half of that after six months. */
    private const float RECENCY_BOOST = 0.1;

    private const float RECENCY_HALF_LIFE_DAYS = 180.0;

    /** Rows per statement when a list of ids or words goes into `IN (…)`. */
    private const int CHUNK = 500;

    public function __construct(
        private Connection $connection,
        private TextAnalyzers $analyzers,
        private ClockInterface $clock,
    ) {
    }

    public function index(SearchDocument $document): void
    {
        $analyzer = $this->analyzers->for($document->locale);
        $title = mb_substr($document->title, 0, 500);
        $body = mb_substr($document->body, 0, self::MAX_BODY_LENGTH);
        $parts = [
            Bm25f::TITLE => $analyzer->tokens($title),
            Bm25f::SUMMARY => $analyzer->tokens($document->summary),
            Bm25f::BODY => $analyzer->tokens($body),
        ];
        $postings = [];
        $words = [];
        foreach ($parts as $part => $tokens) {
            foreach ($tokens as $token) {
                $postings[$token->term][$part] = ($postings[$token->term][$part] ?? 0) + 1;
                $words[$token->normalised] = $token->term;
            }
        }

        $this->connection->transactional(function (Connection $connection) use ($document, $title, $body, $parts, $postings): void {
            $this->delete($this->ids($document->source, $document->ref, $document->locale));
            $connection->insert(self::DOCUMENTS, [
                'source' => $document->source,
                'ref' => $document->ref,
                'locale' => $document->locale,
                'url_path' => $document->path,
                'title' => $title,
                'summary' => $document->summary,
                'body' => $body,
                'breadcrumb' => json_encode($document->breadcrumb, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'visibility' => $document->visibility->value,
                'title_length' => count($parts[Bm25f::TITLE]),
                'summary_length' => count($parts[Bm25f::SUMMARY]),
                'body_length' => count($parts[Bm25f::BODY]),
                'updated_at' => $document->updatedAt,
                'indexed_at' => $this->clock->now(),
            ], ['updated_at' => Types::DATETIME_IMMUTABLE, 'indexed_at' => Types::DATETIME_IMMUTABLE]);
            $id = (int) $connection->lastInsertId();
            foreach ($postings as $term => $frequencies) {
                foreach ($frequencies as $part => $frequency) {
                    $connection->insert(self::POSTINGS, ['term' => (string) $term, 'document_id' => $id, 'part' => $part, 'frequency' => $frequency]);
                }
            }
        });
        $this->remember($document->locale, $words);
    }

    public function remove(string $source, string $ref, ?string $locale = null): void
    {
        $ids = $this->ids($source, $ref, $locale);
        if ($ids !== []) {
            $this->connection->transactional(fn (): null => $this->delete($ids));
        }
    }

    public function clear(?string $locale = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($locale): void {
            if ($locale === null) {
                foreach ([self::POSTINGS, self::DOCUMENTS, self::WORDS] as $table) {
                    $connection->createQueryBuilder()->delete($table)->executeStatement();
                }

                return;
            }
            $ids = array_map(self::int(...), $connection->createQueryBuilder()
                ->select('id')
                ->from(self::DOCUMENTS)
                ->where('locale = :locale')
                ->setParameter('locale', $locale)
                ->executeQuery()
                ->fetchFirstColumn());
            $this->delete($ids);
            $connection->createQueryBuilder()->delete(self::WORDS)->where('locale = :locale')->setParameter('locale', $locale)->executeStatement();
        });
    }

    public function query(SearchQuery $query): SearchResults
    {
        $analyzer = $this->analyzers->for($query->locale);
        $groups = $this->groups($query->locale, array_slice(self::distinct($analyzer->tokens($query->text)), 0, self::MAX_TERMS));
        if ($groups === []) {
            return new SearchResults(self::fit($query, 0));
        }
        $postings = $this->postings(array_values(array_unique(array_merge(...$groups))));
        if ($postings === []) {
            return new SearchResults(self::fit($query, 0));
        }
        $statistics = $this->statistics($query->locale);
        $candidates = $this->candidates($query, $postings, $statistics);
        $terms = $candidates['terms'];
        if ($terms === []) {
            return new SearchResults(self::fit($query, 0));
        }
        $matching = [];
        foreach ($terms as $id => $has) {
            if (self::hasEveryGroup($groups, $has)) {
                $matching[$id] = $has;
            }
        }
        $all = $matching !== [] || count($groups) === 1;
        $found = $all ? $matching : $terms;

        $scorer = new Bm25f(max(count($terms), $statistics['documents']), $statistics['averages'], $candidates['frequency']);
        $now = $this->clock->now()->getTimestamp();
        $scores = [];
        $updated = [];
        $days = [];
        foreach ($found as $id => $has) {
            [$lengths, $time] = $candidates['documents'][$id];
            $changed = $this->timestamp($time, $days);
            $ageDays = max(0.0, ($now - $changed) / 86400);
            $boost = 1.0 + self::RECENCY_BOOST * 0.5 ** ($ageDays / self::RECENCY_HALF_LIFE_DAYS);
            $scores[$id] = $scorer->score($groups, $has, $lengths) * $boost;
            $updated[$id] = $changed;
        }
        // Best score first, then the newest, then the oldest id: sorted in one pass of C, not a PHP callback per pair.
        $ids = array_keys($scores);
        array_multisort(array_values($scores), SORT_DESC, SORT_NUMERIC, array_values($updated), SORT_DESC, SORT_NUMERIC, $ids, SORT_ASC, SORT_NUMERIC);
        $query = self::fit($query, count($ids));
        $page = array_slice($ids, $query->offset(), $query->perPage);

        $hits = [];
        foreach ($this->documents($page) as $id => $document) {
            $hits[] = new SearchHit($document, $scores[$id], self::matchedWords($analyzer, $document, array_map(strval(...), array_keys($found[$id]))));
        }

        return new SearchResults($query, $hits, count($ids), $all);
    }

    public function status(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('locale', 'COUNT(id) AS documents', 'MAX(indexed_at) AS last_indexed')
            ->from(self::DOCUMENTS)
            ->groupBy('locale')
            ->orderBy('locale')
            ->executeQuery()
            ->fetchAllAssociative();

        $status = [];
        foreach ($rows as $row) {
            $last = $this->connection->convertToPHPValue($row['last_indexed'] ?? null, Types::DATETIME_IMMUTABLE);
            $status[] = new SearchIndexStatus(
                self::text($row['locale'] ?? null),
                self::int($row['documents'] ?? null),
                $last instanceof DateTimeImmutable ? $last : null,
            );
        }

        return $status;
    }

    /**
     * The query for the last page of results when it asks for a page after it (an old link, a changed index), since
     * results always answer a page that exists.
     */
    private static function fit(SearchQuery $query, int $total): SearchQuery
    {
        if ($query->page === 1 || $query->offset() < $total) {
            return $query;
        }

        return new SearchQuery($query->text, $query->locale, $query->includeMembersOnly, max(1, (int) ceil($total / $query->perPage)), $query->perPage);
    }

    /**
     * The query's words as groups of terms: one term per word, and for the last word also the terms of the longer
     * words it starts.
     *
     * @param list<Token> $tokens
     *
     * @return list<list<string>>
     */
    private function groups(string $locale, array $tokens): array
    {
        $groups = array_map(static fn (Token $token): array => [$token->term], $tokens);
        $last = end($tokens);
        if ($last === false || mb_strlen($last->normalised) < 2 || strpbrk($last->normalised, '%_\\') !== false) {
            return $groups;
        }
        $longer = $this->connection->createQueryBuilder()
            ->select('word', 'term')
            ->from(self::WORDS)
            ->where('locale = :locale')
            ->andWhere('head = :head')
            ->andWhere('word LIKE :prefix')
            ->setParameter('locale', $locale)
            ->setParameter('head', self::head($last->normalised))
            ->setParameter('prefix', $last->normalised . '%')
            ->orderBy('word')
            ->setMaxResults(self::MAX_PREFIX_TERMS)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($longer as $row) {
            $groups[count($groups) - 1][] = self::text($row['term'] ?? null);
        }
        $groups[count($groups) - 1] = array_values(array_unique($groups[count($groups) - 1]));

        return $groups;
    }

    /**
     * The postings of the terms, in every locale, straight from the index on the terms: which documents have them,
     * in which part and how often. At most {@see MAX_CANDIDATES}, so a very common word can't make a search slow.
     *
     * @param list<string> $terms
     *
     * @return list<array{int|string, string, int|string, int|string}> document id, term, part, frequency
     */
    private function postings(array $terms): array
    {
        /** @var list<array{int|string, string, int|string, int|string}> */
        return $this->connection->createQueryBuilder()
            ->select('document_id', 'term', 'part', 'frequency')
            ->from(self::POSTINGS)
            ->where('term IN (:terms)')
            ->setParameter('terms', $terms, ArrayParameterType::STRING)
            ->setMaxResults(self::MAX_CANDIDATES)
            ->executeQuery()
            ->fetchAllNumeric();
    }

    /**
     * The documents of the query's locale (and visibility) the postings point to: the terms each has and how often
     * in each part, the length of each part and when it last changed, and in how many of them each term is.
     *
     * What scoring needs of each document comes from one index: by id when the postings point to a few of the
     * locale's documents, or all of the locale's documents when they point to many (a common word), which reads
     * fewer index entries than looking each one up.
     *
     * @param list<array{int|string, string, int|string, int|string}> $postings
     * @param array{documents: int, averages: array<int, float>}       $statistics the locale's, from {@see statistics()}
     *
     * @return array{terms: array<int, array<string, array<int, int>>>, documents: array<int, array{array<int, int>, string}>, frequency: array<string, int>}
     */
    private function candidates(SearchQuery $query, array $postings, array $statistics): array
    {
        $ids = array_keys(array_flip(array_map(intval(...), array_column($postings, 0))));
        $select = $this->connection->createQueryBuilder()
            ->select('id', 'title_length', 'summary_length', 'body_length', 'updated_at')
            ->from(self::DOCUMENTS)
            ->where('locale = :locale')
            ->setParameter('locale', $query->locale);
        if (!$query->includeMembersOnly) {
            $select->andWhere('visibility = :public')->setParameter('public', SearchVisibility::Public->value);
        }
        $rows = [];
        if (count($ids) * 4 >= $statistics['documents']) {
            $rows = $select->executeQuery()->fetchAllNumeric();
        } else {
            $select->andWhere('id IN (:ids)');
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                array_push($rows, ...$select->setParameter('ids', $chunk, ArrayParameterType::INTEGER)->executeQuery()->fetchAllNumeric());
            }
        }
        $documents = [];
        /** @var list<array{int|string, int|string, int|string, int|string, string}> $rows */
        foreach ($rows as [$id, $title, $summary, $body, $updated]) {
            $documents[(int) $id] = [[Bm25f::TITLE => (int) $title, Bm25f::SUMMARY => (int) $summary, Bm25f::BODY => (int) $body], $updated];
        }

        // A common word has thousands of postings: the least work per row.
        $terms = [];
        $frequency = [];
        foreach ($postings as [$id, $term, $part, $count]) {
            $id = (int) $id;
            if (!isset($documents[$id])) {
                continue;
            }
            if (!isset($terms[$id][$term])) {
                $frequency[$term] = ($frequency[$term] ?? 0) + 1;
            }
            $terms[$id][$term][(int) $part] = (int) $count;
        }

        return ['terms' => $terms, 'documents' => $documents, 'frequency' => $frequency];
    }

    /**
     * When a document last changed, as a Unix time, from the database's `Y-m-d H:i:s` (in UTC, as the app writes
     * it): DBAL converts each day once and the time of day is added, as thousands of documents can be found. A value
     * in any other form is converted whole.
     *
     * @param array<string, int> $days days converted so far
     */
    private function timestamp(string $updated, array &$days): int
    {
        if (strlen($updated) !== 19 || $updated[10] !== ' ' || $updated[13] !== ':' || $updated[16] !== ':') {
            return $this->time($updated);
        }
        $day = substr($updated, 0, 10);
        $days[$day] ??= $this->time($day . ' 00:00:00');

        return $days[$day] + (int) substr($updated, 11, 2) * 3600 + (int) substr($updated, 14, 2) * 60 + (int) substr($updated, 17, 2);
    }

    private function time(string $value): int
    {
        $time = $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $time instanceof DateTimeImmutable ? $time->getTimestamp() : 0;
    }

    /**
     * How many documents the locale has and the average length of each part, over the documents that have the part:
     * most pages have no summary, and that shouldn't make a summary count as long.
     *
     * @return array{documents: int, averages: array<int, float>}
     */
    private function statistics(string $locale): array
    {
        $stats = $this->connection->createQueryBuilder()
            ->select('COUNT(id) AS documents', 'AVG(NULLIF(title_length, 0)) AS title', 'AVG(NULLIF(summary_length, 0)) AS summary', 'AVG(NULLIF(body_length, 0)) AS body')
            ->from(self::DOCUMENTS)
            ->where('locale = :locale')
            ->setParameter('locale', $locale)
            ->executeQuery()
            ->fetchAssociative();
        $stats = $stats === false ? [] : $stats;
        $average = static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0;

        return [
            'documents' => self::int($stats['documents'] ?? null),
            'averages' => [Bm25f::TITLE => $average($stats['title'] ?? null), Bm25f::SUMMARY => $average($stats['summary'] ?? null), Bm25f::BODY => $average($stats['body'] ?? null)],
        ];
    }

    /**
     * @param list<int> $ids the hits of a page of results, never empty
     *
     * @return array<int, SearchDocument> in the order of the ids
     */
    private function documents(array $ids): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'source', 'ref', 'locale', 'url_path', 'title', 'summary', 'body', 'breadcrumb', 'visibility', 'updated_at')
            ->from(self::DOCUMENTS)
            ->where('id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative();
        $found = [];
        foreach ($rows as $row) {
            $found[self::int($row['id'] ?? null)] = $row;
        }
        $documents = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $documents[$id] = $this->document($found[$id]);
            }
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function document(array $row): SearchDocument
    {
        try {
            $breadcrumb = json_decode(self::text($row['breadcrumb'] ?? null), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $breadcrumb = [];
        }
        $updated = $this->connection->convertToPHPValue($row['updated_at'] ?? null, Types::DATETIME_IMMUTABLE);

        return new SearchDocument(
            self::text($row['source'] ?? null),
            self::text($row['ref'] ?? null),
            self::text($row['locale'] ?? null),
            self::text($row['url_path'] ?? null),
            self::text($row['title'] ?? null),
            $updated instanceof DateTimeImmutable ? $updated : new DateTimeImmutable('@0'),
            self::text($row['summary'] ?? null),
            self::text($row['body'] ?? null),
            is_array($breadcrumb) ? array_values(array_filter($breadcrumb, static fn (mixed $crumb): bool => is_string($crumb) && trim($crumb) !== '')) : [],
            // Anything unexpected is treated as members only, so it is never shown to anonymous visitors.
            SearchVisibility::tryFrom(self::text($row['visibility'] ?? null)) ?? SearchVisibility::Members,
        );
    }

    /**
     * The words of the document whose terms matched, as they are written in it.
     *
     * @param list<string> $terms
     *
     * @return list<string>
     */
    private static function matchedWords(TextAnalyzer $analyzer, SearchDocument $document, array $terms): array
    {
        $wanted = array_fill_keys($terms, true);
        $words = [];
        foreach ([$document->title, $document->summary, $document->body] as $text) {
            foreach ($analyzer->tokens($text) as $token) {
                if (isset($wanted[$token->term]) && !in_array($token->word, $words, true)) {
                    $words[] = $token->word;
                    if (count($words) === self::MAX_MATCHED_WORDS) {
                        return $words;
                    }
                }
            }
        }

        return $words;
    }

    /**
     * @param list<list<string>>              $groups
     * @param array<string, array<int, int>>  $terms
     */
    private static function hasEveryGroup(array $groups, array $terms): bool
    {
        foreach ($groups as $group) {
            foreach ($group as $term) {
                if (isset($terms[$term])) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<Token> the first token of each term
     */
    private static function distinct(array $tokens): array
    {
        $seen = [];
        $distinct = [];
        foreach ($tokens as $token) {
            if (!isset($seen[$token->term])) {
                $seen[$token->term] = true;
                $distinct[] = $token;
            }
        }

        return $distinct;
    }

    /**
     * The ids of the stored documents with a key, in one locale or in every locale.
     *
     * @return list<int>
     */
    private function ids(string $source, string $ref, ?string $locale): array
    {
        $select = $this->connection->createQueryBuilder()
            ->select('id')
            ->from(self::DOCUMENTS)
            ->where('source = :source')
            ->andWhere('ref = :ref')
            ->setParameter('source', $source)
            ->setParameter('ref', $ref);
        if ($locale !== null) {
            $select->andWhere('locale = :locale')->setParameter('locale', $locale);
        }

        return array_values(array_map(self::int(...), $select->executeQuery()->fetchFirstColumn()));
    }

    /**
     * Deletes documents and their postings.
     *
     * @param list<int> $ids
     */
    private function delete(array $ids): null
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ([self::POSTINGS => 'document_id', self::DOCUMENTS => 'id'] as $table => $column) {
                $this->connection->createQueryBuilder()
                    ->delete($table)
                    ->where($column . ' IN (:ids)')
                    ->setParameter('ids', $chunk, ArrayParameterType::INTEGER)
                    ->executeStatement();
            }
        }

        return null;
    }

    /**
     * Adds the words the locale's vocabulary doesn't have yet, for prefix matches.
     *
     * @param array<string, string> $words normalised word => term
     */
    private function remember(string $locale, array $words): void
    {
        foreach (array_chunk(array_keys($words), self::CHUNK) as $chunk) {
            $chunk = array_map(strval(...), $chunk);
            $known = array_fill_keys(array_map(self::text(...), $this->connection->createQueryBuilder()
                ->select('word')
                ->from(self::WORDS)
                ->where('locale = :locale')
                ->andWhere('word IN (:words)')
                ->setParameter('locale', $locale)
                ->setParameter('words', $chunk, ArrayParameterType::STRING)
                ->executeQuery()
                ->fetchFirstColumn()), true);
            foreach ($chunk as $word) {
                if (!isset($known[$word])) {
                    $this->connection->insert(self::WORDS, ['locale' => $locale, 'word' => $word, 'head' => self::head($word), 'term' => $words[$word]]);
                }
            }
        }
    }

    /**
     * The first two characters of a word, which the words it starts with share: what the prefix lookup finds them by.
     */
    private static function head(string $word): string
    {
        return mb_substr($word, 0, 2);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
