<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Site;

use Doctrine\DBAL\Connection;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Search\SearchIndex;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\Upgrade\UpgradeRecord;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRegistryFormat;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestDatabases;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Module\Console\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * `upgrade` (H-4.1) on real sites: one made by SightPress 0.6 (SQLite, `tests/Fixtures/upgrade/demo-0.6.sql`)
 * upgrades in one run and a second run does nothing; `--dry-run` changes no row and no file in `config/`; a site
 * whose migration fails stays in maintenance while the others finish, and a run after the fix completes it. The DB
 * matrix runs the last two on MySQL, MariaDB and PostgreSQL; the skeleton's upgrade workflow (H-4.3) upgrades real
 * 0.6 and 0.7 installs on every engine.
 */
#[CoversNothing]
final class UpgradeTest extends TestCase
{
    private const string AUTH_MIGRATION = 'SightPress\Core\Auth\Migrations\Version20261114130000';

    private string $stdout = '';

    private string $stderr = '';

    public function testASiteMadeBySightPress06UpgradesInOneRunAndASecondRunDoesNothing(): void
    {
        if (TestDatabases::engine() !== 'sqlite') {
            self::markTestSkipped('The 0.6 fixture is a SQLite database; the skeleton\'s upgrade workflow covers the other engines.');
        }
        $project = new TestProject();
        try {
            $database = $project->path() . '/sites/demo.sqlite';
            @mkdir(dirname($database), 0o777, true);
            new PDO('sqlite:' . $database)->exec((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/upgrade/demo-0.6.sql'));
            $project->directory->write('config/sites.php', '<?php return ' . var_export([
                'version' => SiteRegistryFormat::VERSION,
                'sites' => ['demo' => SiteFixture::entry('demo', [
                    'name' => 'Upgrade demo',
                    'domains' => ['example.org'],
                    'locales' => ['en-GB', 'pt-PT'],
                    'db_dsn' => SiteFixture::secretBox()->encrypt('sqlite:///' . $database),
                ])],
            ], true) . ';');
            $kernel = fn (): Kernel => Kernel::fromConfig(
                new TenantConfigLoader()->load($project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]),
                CoreModules::candidates(),
            );

            $before = $this->checksums($kernel(), $project->path());
            self::assertSame(Command::SUCCESS, $this->console($kernel(), ['--dry-run' => true]), $this->stderr);
            self::assertMatchesRegularExpression('/^demo: maintenance mode on; \d+ migrations \(.+\); rebuild the search index; clear the page cache; record the upgrade from an earlier version to .+; maintenance mode off\.$/m', $this->stdout);
            self::assertSame($before, $this->checksums($kernel(), $project->path()), 'a dry run changes no row and no file');

            self::assertSame(Command::INVALID, $this->console($kernel(), ['--skip-check' => true]), 'no backup, no upgrade');
            self::assertStringContainsString('back up every site', $this->stderr);
            self::assertSame($before, $this->checksums($kernel(), $project->path()));

            self::assertSame(Command::SUCCESS, $this->console($kernel(), ['--yes' => true, '--skip-check' => true]), $this->stderr);
            self::assertMatchesRegularExpression('/^demo: ran \d+ migrations\.$/m', $this->stdout);
            self::assertMatchesRegularExpression('/^demo: rebuilt the search index \(\d+ documents\)\.$/m', $this->stdout);
            self::assertMatchesRegularExpression('/^demo: upgraded from an earlier version to .+; maintenance mode off\.$/m', $this->stdout);
            self::assertStringNotContainsString('┌', $this->stdout . $this->stderr, 'plain lines, no drawn tables');

            $upgraded = $kernel();
            $container = Services::get($upgraded->container(), SiteContainerFactory::class)->forSite($this->site($upgraded));
            self::assertSame(0, Services::get($upgraded->container(), \SightPress\Core\Tenant\SiteMigrator::class)->pending($this->site($upgraded)));
            self::assertTrue(Services::get($container, SearchIndex::class)->isCurrent());
            self::assertNotNull(new UpgradeRecord(Services::get($container, Connection::class))->version());
            self::assertNull(Services::get($upgraded->container(), SiteMaintenance::class)->state($this->site($upgraded)));
            self::assertCount(1, Services::get($container, Connection::class)->fetchFirstColumn("SELECT id FROM audit_log WHERE event_action = 'site.upgraded'"));

            $visitor = new Browser($upgraded, 'https://example.org');
            self::assertSame(200, $visitor->request('GET', '/')->getStatusCode());
            self::assertStringContainsString('About us', (string) $visitor->request('GET', '/search?q=about')->getBody(), 'the rebuilt index finds the 0.6 pages');

            $after = $this->checksums($kernel(), $project->path());
            self::assertSame(Command::SUCCESS, $this->console($kernel(), ['--yes' => true, '--skip-check' => true]));
            self::assertSame("Everything is up to date with SightPress {$this->version()}. Nothing to do.\n", $this->stdout);
            self::assertSame($after, $this->checksums($kernel(), $project->path()), 'a second run changes nothing');
        } finally {
            $project->remove();
        }
    }

    public function testASiteWhoseMigrationFailsStaysInMaintenanceAndTheNextRunFinishesIt(): void
    {
        $site = new KernelSite('upgradefail', otherSites: ['blog' => 'blog.example']);
        try {
            // demo: a migration that fails (its table is there, its record isn't); blog: one that is missing.
            Services::get($site->container('demo'), Connection::class)->delete('migration_versions', ['version' => self::AUTH_MIGRATION]);
            $blog = Services::get($site->container('blog'), Connection::class);
            $blog->delete('migration_versions', ['version' => self::AUTH_MIGRATION]);
            $blog->createSchemaManager()->dropTable('auth_remember_tokens');
            Services::get($site->kernel->container(), SiteContainerFactory::class)->evict('demo');
            Services::get($site->kernel->container(), SiteContainerFactory::class)->evict('blog');

            $before = $this->checksums($site->kernel, $site->project->path(), ['demo', 'blog']);
            self::assertSame(Command::SUCCESS, $this->console($site->kernel, ['--dry-run' => true]), $this->stderr);
            self::assertStringContainsString('demo: maintenance mode on; 1 migration (' . self::AUTH_MIGRATION . ')', $this->stdout);
            self::assertStringContainsString('blog: maintenance mode on; 1 migration (' . self::AUTH_MIGRATION . ')', $this->stdout);
            self::assertSame($before, $this->checksums($site->kernel, $site->project->path(), ['demo', 'blog']), 'a dry run changes no row and no file');

            self::assertSame(Command::FAILURE, $this->console($site->kernel, ['--yes' => true, '--skip-check' => true]));
            self::assertMatchesRegularExpression('/^demo: the upgrade failed: .+ The site stays in maintenance mode/m', $this->stderr);
            self::assertStringContainsString("blog: ran 1 migration.\n", $this->stdout);
            self::assertMatchesRegularExpression('/^blog: upgraded from an earlier version to .+; maintenance mode off\.$/m', $this->stdout);
            self::assertStringContainsString('Failed, and in maintenance mode until upgrade finishes there: demo.', $this->stderr);
            $maintenance = Services::get($site->kernel->container(), SiteMaintenance::class);
            self::assertNotNull($maintenance->state($site->site('demo')));
            self::assertNull($maintenance->state($site->site('blog')));

            // The fix: the table the migration makes isn't in the way any more.
            Services::get($site->container('demo'), Connection::class)->createSchemaManager()->dropTable('auth_remember_tokens');
            Services::get($site->kernel->container(), SiteContainerFactory::class)->evict('demo');
            self::assertSame(Command::SUCCESS, $this->console($site->kernel, ['--yes' => true, '--skip-check' => true]), $this->stderr);
            self::assertStringContainsString("blog: already up to date.\n", $this->stdout);
            self::assertStringContainsString("demo: ran 1 migration.\n", $this->stdout);
            self::assertNull($maintenance->state($site->site('demo')));
            self::assertSame(Command::SUCCESS, $this->console($site->kernel, ['--yes' => true, '--skip-check' => true]));
            self::assertStringStartsWith('Everything is up to date', $this->stdout);
        } finally {
            $site->remove();
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function console(Kernel $kernel, array $options): int
    {
        $application = $kernel->console();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'upgrade', ...$options], ['interactive' => false, 'capture_stderr_separately' => true]);
        $this->stdout = $tester->getDisplay();
        $this->stderr = $tester->getErrorOutput();

        return $status;
    }

    /**
     * A checksum of every row of every site's database and of every file in `config/`.
     *
     * @param list<string> $slugs
     *
     * @return array<string, string>
     */
    private function checksums(Kernel $kernel, string $project, array $slugs = ['demo']): array
    {
        $sums = [];
        $containers = Services::get($kernel->container(), SiteContainerFactory::class);
        $sites = Services::get($kernel->container(), SiteRepository::class);
        foreach ($slugs as $slug) {
            $site = $sites->find($slug) ?? throw new \LogicException($slug);
            $connection = Services::get($containers->forSite($site), Connection::class);
            foreach ($connection->createSchemaManager()->listTableNames() as $table) {
                $rows = $connection->fetchAllNumeric('SELECT * FROM ' . $connection->quoteSingleIdentifier($table));
                sort($rows);
                $sums[$slug . ':' . $table] = hash('xxh128', serialize($rows));
            }
            ksort($sums);
            $containers->evict($slug);
        }
        $files = glob($project . '/config/*');
        self::assertNotFalse($files);
        foreach ($files as $file) {
            $sums[basename($file)] = (string) hash_file('xxh128', $file);
        }

        return $sums;
    }

    private function site(Kernel $kernel): \SightPress\Core\Tenant\Site
    {
        return Services::get($kernel->container(), SiteRepository::class)->find('demo') ?? throw new \LogicException('demo');
    }

    private function version(): string
    {
        return \Composer\InstalledVersions::getPrettyVersion('sightpress/core') ?? 'unknown';
    }
}
