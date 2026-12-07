<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Queries;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use SightPress\Core\Infrastructure\Container\Services;

/**
 * Counts and records the SQL a site's database connection runs (H-2.0), test-only. It is a DBAL driver middleware:
 * {@see attach()} swaps it into a site container's connection without any change to how the app builds it, so
 * integration tests and benchmarks see exactly the queries a request makes.
 *
 * Every executed statement is recorded once: a prepared statement when it is executed (as often as it is), a plain
 * query or exec when it runs. {@see shapes()} groups statements with their literals taken out, for N+1 checks.
 */
final class QueryCounter implements Middleware
{
    /** @var list<string> */
    private array $queries = [];

    /** @var list<array{sql: string, params: array<int|string, array{mixed, \Doctrine\DBAL\ParameterType}>}> */
    private array $statements = [];

    /**
     * Puts a counter in front of the site container's database connection. The container's connection is a lazy
     * proxy (ADR-0003); it is reset to a new connection with the same parameters and this middleware, so every
     * service that already holds it counts from now on.
     */
    public static function attach(ContainerInterface $site): self
    {
        $counter = new self();
        $connection = Services::get($site, Connection::class);
        /** @var array{driver?: 'pdo_sqlite'|'pdo_mysql'|'pdo_pgsql', url?: string} $params the site's own, as DBAL gave them */
        $params = $connection->getParams();
        $connection->close();
        new ReflectionClass(Connection::class)->resetAsLazyProxy(
            $connection,
            static fn (): Connection => DriverManager::getConnection($params, new Configuration()->setMiddlewares([$counter])),
        );

        return $counter;
    }

    public function wrap(Driver $driver): Driver
    {
        return new CountingDriver($driver, $this);
    }

    /**
     * @param array<int|string, array{mixed, \Doctrine\DBAL\ParameterType}> $params the values bound to a prepared statement
     */
    public function record(string $sql, array $params = []): void
    {
        $this->queries[] = $sql;
        $this->statements[] = ['sql' => $sql, 'params' => $params];
    }

    /**
     * Forgets what was recorded, for example before the request to measure.
     */
    public function reset(): void
    {
        $this->queries = [];
        $this->statements = [];
    }

    public function count(): int
    {
        return count($this->queries);
    }

    /**
     * The statements in the order they ran, with the values bound to them, to run them again (under `EXPLAIN`).
     *
     * @return list<array{sql: string, params: array<int|string, array{mixed, \Doctrine\DBAL\ParameterType}>}>
     */
    public function statements(): array
    {
        return $this->statements;
    }

    /**
     * @return list<string> the statements in the order they ran
     */
    public function queries(): array
    {
        return $this->queries;
    }

    /**
     * How many statements look like the ORM's (its generated aliases such as `t0.id AS id_1`), to tell entity loads
     * from DBAL reads.
     */
    public function ormCount(): int
    {
        return count(array_filter($this->queries, static fn (string $sql): bool => preg_match('/\b[a-z]\d+_?\.\w+ AS \w+_\d+\b/', $sql) === 1));
    }

    /**
     * The statements with their literals replaced by `?`, and how often each ran, the most frequent first.
     *
     * @return array<string, int>
     */
    public function shapes(): array
    {
        $shapes = [];
        foreach ($this->queries as $sql) {
            $shape = (string) preg_replace(['/\'(?:[^\']|\'\')*\'/', '/\b\d+\b/', '/\(\s*\?(?:\s*,\s*\?)*\s*\)/'], ['?', '?', '(?)'], $sql);
            $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
        }
        arsort($shapes);

        return $shapes;
    }
}
