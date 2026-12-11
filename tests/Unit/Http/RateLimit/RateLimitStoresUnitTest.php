<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\RateLimit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Redis;
use SightPress\Core\Cache\Migrations\Version20261208100000;
use SightPress\Core\Http\RateLimit\DatabaseRateLimitStore;
use SightPress\Core\Http\RateLimit\FallbackRateLimitStore;
use SightPress\Core\Http\RateLimit\FileRateLimitStore;
use SightPress\Core\Http\RateLimit\RateLimitStore;
use SightPress\Core\Http\RateLimit\RateLimitStores;
use SightPress\Core\Http\RateLimit\RedisRateLimitStore;
use SightPress\Core\Infrastructure\Migration\PortableMigration;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\RedisServer;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\RacingConnection;
use SightPress\Core\Tests\Support\SiteFixture;

#[CoversClass(FileRateLimitStore::class)]
#[CoversClass(DatabaseRateLimitStore::class)]
#[CoversClass(RedisRateLimitStore::class)]
#[CoversClass(FallbackRateLimitStore::class)]
#[CoversClass(RateLimitStores::class)]
#[UsesClass(Version20261208100000::class)]
#[UsesClass(PortableMigration::class)]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Tenant')]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Http\Proxy')]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Infrastructure')]
#[UsesClass(\SightPress\Core\Media\MediaLimits::class)]
final class RateLimitStoresUnitTest extends TestCase
{
    /** @var non-empty-string */
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sp-rl-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testFilesCountEveryHitAndKeepTheWindowBefore(): void
    {
        $store = new FileRateLimitStore($this->dir . '/files');
        self::assertSame([1, 0], $store->hit('a', 10, 1, 60));
        self::assertSame([3, 0], $store->hit('a', 10, 2, 60));
        self::assertSame([1, 3], $store->hit('a', 11, 1, 60), 'the next window sees this one');
        self::assertSame([0, 3], $store->hit('a', 11, -5, 60), 'never below nothing');
        self::assertSame([1, 0], $store->hit('a', 13, 1, 60), 'older windows are dropped');
        self::assertSame([1, 0], $store->hit('b', 13, 1, 60), 'keys apart');
        $store->reset('a', 13);
        $store->reset('missing', 13);
        self::assertSame([1, 0], $store->hit('a', 13, 1, 60));
        self::assertStringContainsString('one server only', $store->describe());

        self::assertSame(0, $store->prune(time()), 'nothing has expired');
        file_put_contents($this->dir . '/files/broken.json', '{oops');
        self::assertSame(3, $store->prune(time() + 61), 'expired and damaged files go');
        self::assertSame(0, new FileRateLimitStore($this->dir . '/none')->prune(time()));
    }

    public function testAFolderThatCantBeWrittenIsAClearError(): void
    {
        file_put_contents($this->dir . '-file', 'x');
        $store = new FileRateLimitStore($this->dir . '-file/rate');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('can\'t be written to');
            @$store->hit('a', 1, 1, 60);
        } finally {
            unlink($this->dir . '-file');
        }
    }

    public function testTheDatabaseAddsInOneStepAndSurvivesARaceForTheFirstRow(): void
    {
        $connection = $this->connection();
        $store = new DatabaseRateLimitStore($connection);
        self::assertSame([1, 0], $store->hit('k', 5, 1, 60));
        self::assertSame([2, 0], $store->hit('k', 5, 1, 60));
        self::assertSame([1, 2], $store->hit('k', 6, 1, 60));
        self::assertSame([0, 2], $store->hit('k', 6, -1, 60));
        self::assertStringContainsString('shared by every server', $store->describe());

        // Another server makes the window's first row between this one's update and insert.
        self::assertInstanceOf(RacingConnection::class, $connection);
        $connection->race = ['table' => DatabaseRateLimitStore::TABLE, 'row' => ['limit_key' => 'race', 'window_start' => 9, 'hits' => 4, 'expires_at' => time() + 60]];
        self::assertSame([5, 0], $store->hit('race', 9, 1, 60), 'the loser adds to the winner\'s row');

        $store->reset('k', 6);
        self::assertSame([1, 0], $store->hit('k', 6, 1, 60));
        $connection->insert(DatabaseRateLimitStore::TABLE, ['limit_key' => 'old', 'window_start' => 1, 'hits' => 1, 'expires_at' => 100]);
        self::assertSame(1, $store->prune(time()));
    }

    public function testRedisCountsInOneTransaction(): void
    {
        $redis = $this->createMock(Redis::class);
        $redis->expects(self::once())->method('multi')->willReturn($redis);
        $redis->expects(self::once())->method('incrBy')->with('p.k:7', 2)->willReturn($redis);
        $redis->expects(self::once())->method('expire')->with('p.k:7', 60)->willReturn($redis);
        $redis->expects(self::once())->method('get')->with('p.k:6')->willReturn($redis);
        $redis->method('exec')->willReturnOnConsecutiveCalls([3, true, '4'], false);
        $redis->expects(self::once())->method('del')->with(['p.k:7', 'p.k:6'])->willReturn(2);
        $connections = 0;
        $store = new RedisRateLimitStore(static function () use ($redis, &$connections): Redis {
            ++$connections;

            return $redis;
        }, 'p.', 'redis:6379');

        self::assertSame([3, 4], $store->hit('k', 7, 2, 60));
        $store->reset('k', 7);
        self::assertSame(0, $store->prune(time()));
        self::assertSame('in Redis at redis:6379, shared by every server', $store->describe());
        self::assertSame(1, $connections);
    }

    public function testRedisThatDoesntAnswerIsAnError(): void
    {
        $redis = self::createStub(Redis::class);
        $redis->method('exec')->willReturn(false);
        $this->expectException(\RuntimeException::class);
        new RedisRateLimitStore(static fn (): Redis => $redis, 'p.')->hit('k', 1, 1, 60);
    }

    public function testASharedStoreThatFailsFallsBackToThisServerAndSaysWhyOnce(): void
    {
        $broken = self::createStub(RateLimitStore::class);
        $broken->method('hit')->willThrowException(new \RuntimeException('down'));
        $broken->method('describe')->willReturn('in Redis');
        $broken->method('prune')->willReturn(2);
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $store = $context['store'] ?? '';
                $reason = $context['message'] ?? '';
                $this->lines[] = strtr((string) $message, ['{store}' => is_string($store) ? $store : '', '{message}' => is_string($reason) ? $reason : '']);
            }
        };
        $local = new FileRateLimitStore($this->dir);
        $store = new FallbackRateLimitStore($broken, $local, $logger);
        self::assertSame([1, 0], $store->hit('k', 1, 1, 60));
        self::assertSame([2, 0], $store->hit('k', 1, 1, 60));
        self::assertSame(['Rate limits are counted on this server only for now, because in Redis failed: down'], $logger->lines);
        self::assertSame('in Redis', $store->describe());
        self::assertSame(2, $store->prune(time()));
        $store->reset('k', 1);
        self::assertSame([1, 0], $local->hit('k', 1, 1, 60), 'reset on this server too');

        $resetFails = self::createStub(RateLimitStore::class);
        $resetFails->method('reset')->willThrowException(new \RuntimeException('down'));
        $resetFails->method('hit')->willReturn([9, 9]);
        $resetFails->method('describe')->willReturn('db');
        $other = new FallbackRateLimitStore($resetFails, $local, new NullLogger());
        $other->reset('k', 1);
        $other->reset('k', 1);
        self::assertSame([1, 0], $other->hit('k', 1, 1, 60), 'after a failure this server counts');

        $healthy = new FallbackRateLimitStore($local, new FileRateLimitStore($this->dir . '/other'), new NullLogger());
        self::assertSame([2, 0], $healthy->hit('k', 1, 1, 60));
    }

    public function testEachSitesStoreFollowsTheCacheStore(): void
    {
        $site = SiteFixture::site();
        $connection = $this->connection();
        $container = new ArrayContainer([Connection::class => $connection]);

        $files = $this->stores(TenantCache::FILES)->forSite($site, $container);
        self::assertInstanceOf(FileRateLimitStore::class, $files);
        self::assertStringContainsString($this->dir . '/rate-limits/' . $site->id, $files->describe());

        $database = $this->stores(TenantCache::DATABASE)->forSite($site, $container);
        self::assertSame([1, 0], $database->hit('k', 1, 1, 60));
        self::assertEquals(1, $connection->createQueryBuilder()->select('COUNT(*)')->from('rate_limit')->fetchOne());

        $redis = $this->createMock(Redis::class);
        $redis->method('exec')->willReturn([1, true, false]);
        $redis->expects(self::once())->method('incrBy')->with('sp.' . $site->id . '.rate.k:1', 1);
        $shared = $this->stores(TenantCache::REDIS, static fn (): Redis => $redis)->forSite($site, $container);
        self::assertSame([1, 0], $shared->hit('k', 1, 1, 60));
        self::assertSame('in Redis at redis:6379, shared by every server', $shared->describe());

        $unconfigured = new RateLimitStores($this->config(new TenantCache(store: TenantCache::REDIS)), new NullLogger())->forSite($site, $container);
        self::assertSame([1, 0], $unconfigured->hit('k', 1, 1, 60), 'no server: counted on this one');
        self::assertSame('in Redis at Redis, shared by every server', $unconfigured->describe());

        self::assertStringContainsString('/rate-limits/tenant', $this->stores(TenantCache::REDIS)->tenant()->describe());
    }

    public function testSystemCheckSaysWhereLimitsAreCounted(): void
    {
        self::assertStringContainsString('in files in ' . $this->dir . '/rate-limits', $this->stores(TenantCache::FILES)->describe());
        self::assertSame('Rate limits are counted in each site\'s database, shared by every server.', $this->stores(TenantCache::DATABASE)->describe());
        self::assertSame('Rate limits are counted in Redis at redis:6379, shared by every server.', $this->stores(TenantCache::REDIS)->describe());
        self::assertSame('Rate limits are counted in Redis at an unknown address, shared by every server.', new RateLimitStores($this->config(new TenantCache(store: TenantCache::REDIS)), new NullLogger())->describe());
        self::assertStringContainsString('Without APP_SECRET each server keeps its own key', new RateLimitStores($this->config(new TenantCache(store: TenantCache::DATABASE), null), new NullLogger())->describe());
    }

    public function testWithoutAppSecretTheKeyIsRandomAndKeptNotAFixedString(): void
    {
        self::assertSame(SiteFixture::SECRET, $this->stores(TenantCache::FILES)->secret());

        $stores = new RateLimitStores($this->config(new TenantCache(store: TenantCache::FILES), null), new NullLogger());
        $key = $stores->secret();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        self::assertSame($key, $stores->secret(), 'made once, then kept');
        self::assertSame(0o600, fileperms($this->dir . '/' . RateLimitStores::KEY_FILE) & 0o777);

        file_put_contents($this->dir . '/' . RateLimitStores::KEY_FILE, 'short');
        self::assertSame('short', trim((string) file_get_contents($this->dir . '/' . RateLimitStores::KEY_FILE)));
        $replaced = $stores->secret();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $replaced, 'a damaged key file is never used');
        self::assertNotSame('short', $replaced);
    }

    /**
     * @param TenantCache::FILES|TenantCache::DATABASE|TenantCache::REDIS $store
     */
    private function stores(string $store, ?\Closure $redis = null): RateLimitStores
    {
        $cache = new TenantCache(store: $store, redis: $store === TenantCache::REDIS ? RedisServer::fromDsn('redis://redis:6379') : null);

        return new RateLimitStores($this->config($cache), new NullLogger(), $redis);
    }

    /**
     * @param non-empty-string|null $secret
     */
    private function config(TenantCache $cache, ?string $secret = SiteFixture::SECRET): TenantConfig
    {
        return new TenantConfig('/p', Environment::Test, false, '/p/r.php', '/p/sites', $this->dir, '/p/log', Level::Notice, secret: $secret, cache: $cache);
    }

    private function connection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => RacingConnection::class]);
        $schema = new Schema();
        new Version20261208100000($connection, new NullLogger())->up($schema);
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }

        return $connection;
    }
}
