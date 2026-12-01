<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Template;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\Migrations\Version20261201100000 as MoveSpanish;
use SightPress\Core\User\UserRepository;

/**
 * The three regions that were there before the catalogues were split into languages and regions (ADR-0090) show what
 * they showed: the admin dashboard, byte for byte (without what differs from run to run, and the list of languages).
 * Someone who had chosen Spanish gets the Spanish of Spain, with the same texts.
 */
#[CoversNothing]
final class RegionsKeepTheirTextTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('regions');
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function languages(): iterable
    {
        yield 'British English' => ['en-GB', 'en-GB'];
        yield 'European Portuguese' => ['pt-PT', 'pt-PT'];
        yield 'Spanish, chosen before there were regions' => ['es', 'es-ES'];
    }

    #[DataProvider('languages')]
    public function testTheDashboardReadsAsItDid(string $chosen, string $region): void
    {
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now, locale: $chosen);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        $users = Services::get($container, UserRepository::class);
        $users->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('admin') ?? throw new \LogicException('admin'));

        $connection = Services::get($container, Connection::class);
        $migration = new MoveSpanish($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
        self::assertSame($region, $connection->createQueryBuilder()->select('locale')->from('users')->fetchOne());

        $ada = new Browser($this->site->kernel, 'https://example.org');
        $ada->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);
        $html = (string) $ada->request('GET', '/admin')->getBody();

        self::assertStringEqualsFile(dirname(__DIR__, 2) . '/Fixtures/snapshots/dashboard.' . $region . '.txt', self::text($html));
    }

    /**
     * The texts people read, one per line, without the widgets: they depend on the server's settings.
     */
    private static function text(string $html): string
    {
        $html = (string) preg_replace(['#<section class="(?:alert|admin-panel admin-widget)\b.*?</section>#s', '#<(script|style|select|time)\b.*?</\1>#s', '#<[^>]+>#'], "\n", $html);
        $lines = array_filter(array_map(trim(...), explode("\n", html_entity_decode($html, ENT_QUOTES | ENT_HTML5))), static fn (string $line): bool => $line !== '');

        return implode("\n", $lines) . "\n";
    }
}
