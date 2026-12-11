<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Http\RateLimit;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Http\RateLimit\DatabaseRateLimitStore;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Rbac\RbacSeeder;
use SightPress\Core\Tenant\RedisServer;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteMigrator;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestDatabases;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Core\Tests\Support\TestService;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * Shared rate limits (H-1.4, ADR-0102) through the whole kernel: two kernels on one project, each with its own cache
 * folder, stand for two web servers behind a load balancer, and each request goes to the other one. With `database`
 * and `redis` they count the same tries, so two servers don't double any limit; with `files` each server counts its
 * own (one host only, as documented). Redis runs when SIGHTPRESS_TEST_REDIS_DSN names a server.
 */
#[CoversNothing]
final class SharedRateLimitsFlowTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private TestProject $project;

    /** @var list<Kernel> */
    private array $servers = [];

    private int $next = 0;

    /** @var array<string, string> */
    private array $cookies = [];

    protected function tearDown(): void
    {
        if (isset($this->project)) {
            $this->project->remove();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sharedStores(): iterable
    {
        yield 'database' => ['database'];
        yield 'redis' => ['redis'];
    }

    #[DataProvider('sharedStores')]
    public function testTwoServersShareTheSignInLimitOfOneAccountAndClient(string $store): void
    {
        $this->servers($store);

        self::assertSame([422, 422, 422, 422, 422, 429], $this->wrongTries(6, static fn (): string => '192.0.2.21'), 'five tries in all, whichever server answers');
        self::assertSame(429, $this->signIn(self::PASSWORD, '192.0.2.21')->getStatusCode(), 'and then not even the right password, on either server');
        self::assertSame(429, $this->signIn(self::PASSWORD, '192.0.2.21')->getStatusCode());
    }

    #[DataProvider('sharedStores')]
    public function testABotnetSpreadOverTwoServersGetsTenTriesAtOneAccount(string $store): void
    {
        $this->servers($store);

        $answers = $this->wrongTries(14, static fn (int $try): string => '198.51.100.' . (10 + $try));

        self::assertSame(array_fill(0, 10, 422), array_slice($answers, 0, 10));
        self::assertSame(array_fill(0, 4, 429), array_slice($answers, 10), 'the account\'s limit holds across clients and servers');
    }

    public function testTheDatabaseKeepsOnlyKeyedHashesOfTheKeys(): void
    {
        $this->servers('database');
        $this->wrongTries(2, static fn (): string => '192.0.2.21');

        $rows = Services::get($this->site(), Connection::class)->createQueryBuilder()->select('*')->from(DatabaseRateLimitStore::TABLE)->fetchAllAssociative();
        self::assertNotSame([], $rows);
        $everything = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('ada', $everything);
        self::assertStringNotContainsString('192.0.2.21', $everything);
    }

    public function testWithFilesEachServerCountsItsOwn(): void
    {
        $this->servers('files');

        self::assertSame(array_fill(0, 10, 422), $this->wrongTries(10, static fn (): string => '192.0.2.21'), 'five on each server: files are for one host');
        self::assertSame([429, 429], $this->wrongTries(2, static fn (): string => '192.0.2.21'));
    }

    /**
     * Wrong passwords for ada, alternating servers. Returns the status of each answer.
     *
     * @param callable(int): string $client the client address of each try
     *
     * @return list<int>
     */
    private function wrongTries(int $tries, callable $client): array
    {
        $answers = [];
        for ($try = 0; $try < $tries; ++$try) {
            $answers[] = $this->signIn('wrong password ' . $try, $client($try))->getStatusCode();
        }

        return $answers;
    }

    /**
     * One try on the next server in turn: the form and the answer from the same one.
     */
    private function signIn(string $password, string $client): ResponseInterface
    {
        $server = $this->servers[$this->next++ % count($this->servers)];
        $form = $this->request($server, 'GET', '/login', [], $client);
        preg_match_all('/<input type="hidden" name="(csrf_[a-z]+)" value="([^"]+)">/', (string) $form->getBody(), $hidden, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(2, count($hidden), 'the form has its CSRF token');
        $fields = ['email' => 'ada@example.org', 'password' => $password];
        foreach (array_slice($hidden, 0, 2) as [, $name, $value]) {
            $fields[$name] = html_entity_decode($value);
        }

        return $this->request($server, 'POST', '/login', $fields, $client);
    }

    private function servers(string $store): void
    {
        if ($store === 'redis') {
            TestService::address('SIGHTPRESS_TEST_REDIS_DSN', RedisServer::available());
        }
        $this->project = new TestProject();
        $dsn = TestDatabases::dsn('ratelimits', $this->project->path());
        $this->project->directory->write('config/sites.php', '<?php return ' . var_export([
            'version' => 2,
            'sites' => ['demo' => SiteFixture::entry('demo', [
                // A new id every run: Redis keys carry it, so counts from an earlier run on the same server don't count.
                'id' => SiteFixture::id('demo-' . bin2hex(random_bytes(6))),
                'domains' => ['example.org'],
                'db_dsn' => SiteFixture::secretBox()->encrypt($dsn),
            ])],
        ], true) . ';');
        $this->servers = [$this->kernel($store, 1), $this->kernel($store, 2)];

        $site = $this->site();
        $sites = Services::get($this->servers[0]->container(), SiteRepository::class);
        Services::get($this->servers[0]->container(), SiteMigrator::class)->migrate($sites->find('demo') ?? throw new \LogicException('demo'));
        Services::get($site, RbacSeeder::class)->seed();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'UTC', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher()->hash(self::PASSWORD), new DateTimeImmutable());
        Services::get($site, UserRepository::class)->save($user);
    }

    /**
     * A server with its own cache folder: only the store the tenant chose can share counts.
     */
    private function kernel(string $store, int $server): Kernel
    {
        $this->project->directory->write('config/tenant.php', '<?php return ' . var_export([
            'session' => ['store' => $store, 'path' => $this->project->path() . '/var/sessions'],
            'cache_dir' => $this->project->path() . '/var/cache-server-' . $server,
        ], true) . ';');

        return Kernel::fromConfig(
            new TenantConfigLoader()->load($this->project->path(), [
                'APP_ENV' => 'test',
                'APP_SECRET' => SiteFixture::SECRET,
                'SESSION_REDIS_DSN' => (string) getenv('SIGHTPRESS_TEST_REDIS_DSN'),
            ]),
            CoreModules::candidates(),
        );
    }

    private function site(): ContainerInterface
    {
        $container = $this->servers[0]->container();
        $site = Services::get($container, SiteRepository::class)->find('demo') ?? throw new \LogicException('demo');

        return Services::get($container, SiteContainerFactory::class)->forSite($site);
    }

    /**
     * @param array<string, string> $body
     */
    private function request(Kernel $kernel, string $method, string $path, array $body, string $client): ResponseInterface
    {
        $request = new ServerRequest($method, 'https://example.org' . $path, [], null, '1.1', ['REMOTE_ADDR' => $client])
            ->withCookieParams($this->cookies);
        if ($body !== []) {
            $request = $request->withParsedBody($body);
        }

        $response = $kernel->handle($request);
        $kernel->terminate();
        foreach ($response->getHeader('Set-Cookie') as $cookie) {
            [$pair] = explode(';', $cookie, 2);
            [$name, $value] = explode('=', $pair, 2);
            if ($value === '' || str_contains($cookie, 'Max-Age=0')) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $value;
            }
        }

        return $response;
    }
}
