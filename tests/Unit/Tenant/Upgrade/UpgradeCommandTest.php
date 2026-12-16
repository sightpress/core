<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Tenant\Upgrade;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Assistant\Help\HelpIndex;
use SightPress\Core\Cli\CollectedOutput;
use SightPress\Core\Cli\GivenCommandInput;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Crypto\SecretBox;
use SightPress\Core\Kernel;
use SightPress\Core\Media\Command\SystemCheckCommand;
use SightPress\Core\Module\ModulePolicy;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\SiteModuleStore;
use SightPress\Core\Site\Command\ClearCacheCommand;
use SightPress\Core\Tenant\Upgrade\UpgradeCommand;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\Upgrade\Installation;
use SightPress\Core\Tenant\Upgrade\SitePlan;
use SightPress\Core\Tenant\Upgrade\UpgradeRecord;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteMigrator;
use SightPress\Core\Tenant\SiteRegistryUpgrader;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\SiteStatus;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Core\Theme\Command\PublishThemeAssetsCommand;
use SightPress\Module\Console\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

#[CoversClass(UpgradeCommand::class)]
#[CoversClass(SitePlan::class)]
#[CoversClass(UpgradeRecord::class)]
#[CoversClass(GivenCommandInput::class)]
#[CoversClass(CollectedOutput::class)]
#[CoversClass(SiteMigrator::class)]
#[UsesNamespace('SightPress\Core')]
final class UpgradeCommandTest extends TestCase
{
    private const string AUTH_MIGRATION = 'SightPress\Core\Auth\Migrations\Version20261114130000';

    private TestProject $project;

    private string $stdout = '';

    private string $stderr = '';

    protected function setUp(): void
    {
        $this->project = new TestProject(['session' => ['store' => 'files']]);
    }

    protected function tearDown(): void
    {
        @chmod($this->project->path() . '/config', 0o775);
        @chmod($this->project->path() . '/var/maintenance', 0o775);
        $this->project->remove();
    }

    public function testWithNoSitesThereIsNothingToDoAndAnUnknownSiteIsExplained(): void
    {
        self::assertSame(Command::SUCCESS, $this->upgrade());
        self::assertMatchesRegularExpression('/^Everything is up to date with SightPress .+\. Nothing to do\.\n$/', $this->stdout);
        self::assertSame(Command::INVALID, $this->upgrade(['--site' => 'ghost']));
        self::assertSame("There is no site \"ghost\". See the sites with site:list.\n", $this->stderr);
    }

    public function testARegistryThatCantBeReadStopsIt(): void
    {
        $this->project->directory->write('config/sites.php', '<?php return "no sites";');

        self::assertSame(Command::FAILURE, $this->upgrade());
        self::assertStringContainsString('must return an array', $this->stderr);
    }

    public function testAnOlderRegistryIsUpgradedFirstThenEverySite(): void
    {
        $database = $this->database('demo');
        touch($database);
        $this->project->directory->write('config/sites.php', '<?php return ' . var_export(['version' => 1, 'sites' => [
            'demo' => SiteFixture::entry('demo', ['db_dsn' => SiteFixture::secretBox()->encrypt('sqlite:///' . $database)]),
        ]], true) . ';');

        self::assertSame(Command::SUCCESS, $this->upgrade(['--dry-run' => true]));
        self::assertStringContainsString("Site registry: upgrade from format version 1 to 2.", $this->stdout);
        self::assertFileDoesNotExist($this->project->path() . '/config/sites.php.bak');

        self::assertSame(Command::SUCCESS, $this->upgrade(['--yes' => true, '--skip-check' => true]), $this->stderr);
        self::assertStringContainsString("Checks passed: PHP and its extensions (system:check skipped).\nUpgraded the site registry from format version 1 to 2.\ndemo: maintenance mode on.\n", $this->stdout);
        self::assertMatchesRegularExpression('/^demo: ran \d+ migrations\.$/m', $this->stdout);
        self::assertMatchesRegularExpression('/^demo: set up the missing roles /m', $this->stdout, 'what the modules add after their migrations');
        self::assertStringContainsString("demo: rebuilt the search index (0 documents).\ndemo: cleared the page cache.\n", $this->stdout);
        self::assertMatchesRegularExpression('/^demo: upgraded from an earlier version to .+; maintenance mode off\.\nUpgraded 1 site to SightPress .+\.\n$/m', $this->stdout);
        self::assertSame('', $this->stderr);
        self::assertSame(0, Services::get($this->kernel()->container(), SiteMigrator::class)->pending($this->site('demo')));
    }

    public function testARegistryThatCantBeUpgradedChangesNothingElse(): void
    {
        touch($this->database('demo'));
        $this->project->directory->write('config/sites.php', '<?php return ' . var_export(['version' => 1, 'sites' => [
            'demo' => SiteFixture::entry('demo', ['db_dsn' => SiteFixture::secretBox()->encrypt('sqlite:///' . $this->database('demo'))]),
        ]], true) . ';');
        chmod($this->project->path() . '/config', 0o555);

        self::assertSame(Command::FAILURE, $this->upgrade(['--yes' => true, '--skip-check' => true]));
        self::assertStringStartsWith('The site registry could not be upgraded, so nothing else was done: ', $this->stderr);
        self::assertSame(0, filesize($this->database('demo')));
    }

    public function testTheChecksAndTheBackupReminderComeBeforeAnyChange(): void
    {
        $this->project->remove();
        $this->project = new TestProject(['session' => ['store' => 'files'], 'modules' => ['defaults' => ['acme.missing' => true]]]);
        $this->create('demo');

        self::assertSame(UpgradeCommand::CHECKS_FAILED, $this->upgrade(['--yes' => true]), 'system:check finds a problem');
        self::assertStringContainsString('names module "acme.missing"', $this->stderr);
        self::assertStringEndsWith("Nothing was changed. Fix the problems above, then run upgrade again. system:check gives the details.\n", $this->stderr);
        self::assertSame(Command::INVALID, $this->upgrade(['--skip-check' => true]));
        self::assertStringStartsWith('Before you upgrade, back up every site\'s database and files', $this->stderr);
        self::assertNull(new UpgradeRecord($this->connection('demo'))->version());

        $output = new CollectedOutput();
        $command = $this->command(new Installation('9.9.9', 'new', ['php' => '>=99'], '8.5.0'));
        self::assertSame(UpgradeCommand::CHECKS_FAILED, $command->run(new GivenCommandInput(flags: ['yes', 'skip-check']), $output));
        self::assertSame('SightPress 9.9.9 needs PHP >=99, and this is PHP 8.5.0.', $output->errors[0]);
    }

    public function testADryRunListsWhatEachSiteNeedsAndChangesNothing(): void
    {
        $this->create('demo');
        $this->create('fresh');
        $this->create('clash');
        $this->create('helper');
        $this->forgetAuthMigration('clash');
        Services::get($this->services('helper'), SiteModuleStore::class)->save('assistant', true, new DateTimeImmutable(), null);
        $this->register('broken', new SecretBox('another-secret-0123456789abcdef0123456789')->encrypt('sqlite:///x'));
        touch($this->database('empty'));
        $this->register('empty', SiteFixture::secretBox()->encrypt('sqlite:///' . $this->database('empty')));
        self::assertSame(Command::SUCCESS, $this->upgrade(['--yes' => true, '--skip-check' => true, '--site' => 'fresh']));

        self::assertSame(Command::SUCCESS, $this->upgrade(['--dry-run' => true]));
        self::assertMatchesRegularExpression('/^Dry run: nothing is changed\. Upgrading to SightPress .+ would do this\.$/m', $this->stdout);
        self::assertMatchesRegularExpression('/^demo: maintenance mode on; no migrations; rebuild the search index; clear the page cache; record the upgrade from an earlier version to .+; maintenance mode off\.$/m', $this->stdout);
        self::assertStringContainsString("fresh: up to date, left alone.\n", $this->stdout);
        self::assertStringContainsString('clash: maintenance mode on; 1 migration (' . self::AUTH_MIGRATION . '); rebuild', $this->stdout);
        self::assertStringContainsString('helper: maintenance mode on; 1 migration (SightPress\\Core\\Assistant\\Migrations\\', $this->stdout, 'the assistant\'s table');
        self::assertMatchesRegularExpression('/^empty: maintenance mode on; \d+ migrations \(.+\); rebuild the search index; clear the page cache; record the upgrade from an earlier version to .+; maintenance mode off\.$/m', $this->stdout);
        self::assertSame(0, filesize($this->database('empty')));
        self::assertMatchesRegularExpression('/^broken: its database can\'t be read, so upgrade will try and probably stop there: /m', $this->stdout);
        self::assertStringEndsWith("Once for all sites: empty the cache folder, publish the themes' files, check the assistant's help index.\nBefore the real run, back up every site's database and files, the .env file and the config folder.\n", $this->stdout);
        self::assertNull(new UpgradeRecord($this->connection('demo'))->version());
        self::assertFileDoesNotExist($this->project->path() . '/var/maintenance/demo.json');

        self::assertSame(Command::SUCCESS, $this->upgrade(['--dry-run' => true, '--site' => 'demo']));
        self::assertStringEndsWith("Once for all sites: empty the cache folder, publish the themes' files.\nBefore the real run, back up every site's database and files, the .env file and the config folder.\n", $this->stdout);
    }

    public function testEachSiteGoesThroughAndAFailedOneStaysInMaintenance(): void
    {
        $this->create('demo');
        $this->create('nosearch', ['--without' => 'search']);
        $this->create('clash');
        $this->create('helper');
        $this->forgetAuthMigration('clash');
        $this->forgetAuthMigration('demo');
        $this->connection('demo')->createSchemaManager()->dropTable('auth_remember_tokens');
        Services::get($this->services('helper'), SiteModuleStore::class)->save('assistant', true, new DateTimeImmutable(), null);
        $this->register('broken', new SecretBox('another-secret-0123456789abcdef0123456789')->encrypt('sqlite:///x'));
        mkdir($this->project->path() . '/var/maintenance', 0o775, true);
        mkdir($this->project->path() . '/var/maintenance/broken.json');

        self::assertSame(Command::FAILURE, $this->upgrade(['--yes' => true, '--skip-check' => true]));
        self::assertStringContainsString("clash: maintenance mode on.\ndemo: maintenance mode on.\nhelper: maintenance mode on.\nnosearch: maintenance mode on.\n", $this->stdout);
        self::assertStringContainsString("demo: ran 1 migration.\n", $this->stdout);
        self::assertStringContainsString("nosearch: no migrations to run.\nnosearch: cleared the page cache.\n", $this->stdout, 'no search, no index');
        self::assertStringContainsString("helper: ran 1 migration.\n", $this->stdout);
        self::assertMatchesRegularExpression('/^The assistant\'s help index has \d+ sections of the documentation\.$/m', $this->stdout);
        self::assertMatchesRegularExpression('/^Upgraded 3 sites to SightPress .+\.$/m', $this->stdout);
        self::assertMatchesRegularExpression('/^broken: maintenance mode could not be turned on, so the site was left as it was: /m', $this->stderr);
        self::assertMatchesRegularExpression('/^clash: the upgrade failed: .+\. The site stays in maintenance mode: fix the problem, then run upgrade again\.$/m', $this->stderr);
        self::assertStringEndsWith("Failed, and in maintenance mode until upgrade finishes there: broken, clash.\n", $this->stderr);
        self::assertFileExists($this->project->path() . '/var/maintenance/clash.json');
        self::assertFileDoesNotExist($this->project->path() . '/var/maintenance/demo.json');

        $summary = $this->connection('demo')->fetchOne("SELECT summary FROM audit_log WHERE event_action = 'site.upgraded'");
        self::assertIsString($summary);
        self::assertMatchesRegularExpression('/^Upgraded SightPress from an earlier version to .+\.$/', $summary);

        $this->connection('clash')->createSchemaManager()->dropTable('auth_remember_tokens');
        $this->register('broken', SiteFixture::secretBox()->encrypt('sqlite:///x'), SiteStatus::Deleted);
        self::assertSame(Command::SUCCESS, $this->upgrade(['--yes' => true, '--skip-check' => true]), $this->stderr);
        self::assertStringContainsString("clash: maintenance mode on.\ndemo: already up to date.\nhelper: already up to date.\nnosearch: already up to date.\n", $this->stdout);
        self::assertMatchesRegularExpression('/^clash: upgraded from an earlier version to .+; maintenance mode off\.$/m', $this->stdout);
        self::assertSame(new UpgradeRecord($this->connection('demo'))->version(), new UpgradeRecord($this->connection('clash'))->version());
    }

    public function testStopOnErrorLeavesTheRestWaitingInMaintenance(): void
    {
        $this->register('broken', new SecretBox('another-secret-0123456789abcdef0123456789')->encrypt('sqlite:///x'));
        $this->create('demo');
        mkdir($this->project->path() . '/var/maintenance', 0o775, true);
        mkdir($this->project->path() . '/var/maintenance/broken.json');

        self::assertSame(Command::FAILURE, $this->upgrade(['--yes' => true, '--skip-check' => true, '--stop-on-error' => true]));
        self::assertStringContainsString("demo: maintenance mode on.\n", $this->stdout);
        self::assertStringNotContainsString('demo: no migrations', $this->stdout);
        self::assertStringEndsWith("Failed, and in maintenance mode until upgrade finishes there: broken.\nNot upgraded yet because of --stop-on-error, and in maintenance mode until upgrade finishes there: demo.\n", $this->stderr);
        self::assertFileExists($this->project->path() . '/var/maintenance/demo.json');
    }

    public function testAMissingHelpIndexAndAFlagThatCantBeRemovedAreReported(): void
    {
        $this->create('helper');
        Services::get($this->services('helper'), SiteModuleStore::class)->save('assistant', true, new DateTimeImmutable(), null);
        // The theme's preview folder holds something else, so its files can't be published.
        self::assertSame(Command::SUCCESS, $this->console(['command' => 'theme:publish-assets', '--no-screenshot' => true]));
        $preview = glob($this->project->path() . '/public/themes/*/*/preview')[0] ?? throw new \LogicException('no preview');
        unlink($preview . '/index.html');
        file_put_contents($preview . '/notes.txt', 'mine');
        $folder = $this->project->path() . '/var/maintenance';
        $calls = 0;
        // The clock is read when the site starts and when it is done: lock the flag's folder in between.
        $command = $this->command(new Installation(), new HelpIndex($this->project->path() . '/missing.json'), static function () use (&$calls, $folder): float {
            if (++$calls === 2) {
                chmod($folder, 0o555);
            }

            return $calls * 1.5;
        });

        $output = new CollectedOutput();
        self::assertSame(Command::FAILURE, $command->run(new GivenCommandInput(flags: ['yes', 'skip-check']), $output));
        self::assertContains('helper: done in 1.5 s.', $output->lines);
        self::assertContains('The assistant\'s help index is missing or empty, so it can\'t answer questions about SightPress. Install SightPress again with Composer.', $output->errors);
        self::assertCount(1, (array) preg_grep('/^helper: the upgrade could not be recorded, so the site stays in maintenance mode: .+can\'t be removed\. Run upgrade again\.$/', $output->errors));
        self::assertContains('Upgraded 0 sites to SightPress ' . new Installation()->version() . '.', $output->lines);
        self::assertContains('The preview of "SightPress Default" could not be published.', array_map(static fn (string $error): string => substr($error, 0, (int) strpos($error, '.') + 1), $output->errors));

        $input = new GivenCommandInput(['slug' => 'demo'], ['site' => 'blog'], ['yes']);
        self::assertSame(['demo', null, 'blog', null, true, false], [$input->argument('slug'), $input->argument('other'), $input->option('site'), $input->option('other'), $input->flag('yes'), $input->flag('no')]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function upgrade(array $options = []): int
    {
        return $this->console(['command' => 'upgrade', ...$options]);
    }

    /**
     * @param (\Closure(): float)|null $seconds
     */
    private function command(Installation $installation, ?HelpIndex $help = null, ?\Closure $seconds = null): UpgradeCommand
    {
        $tenant = $this->kernel()->container();

        return new UpgradeCommand(
            Services::get($tenant, SiteRepository::class),
            Services::get($tenant, SiteContainerFactory::class),
            Services::get($tenant, SiteMigrator::class),
            Services::get($tenant, ModuleRegistry::class),
            Services::get($tenant, ModulePolicy::class),
            Services::get($tenant, SiteRegistryUpgrader::class),
            Services::get($tenant, SiteMaintenance::class),
            Services::get($tenant, EventDispatcherInterface::class),
            Services::get($tenant, ClockInterface::class),
            Services::get($tenant, SystemCheckCommand::class),
            Services::get($tenant, ClearCacheCommand::class),
            Services::get($tenant, PublishThemeAssetsCommand::class),
            $installation,
            $help ?? new HelpIndex(),
            $seconds,
        );
    }

    /**
     * @param array<string, string> $options
     */
    private function create(string $slug, array $options = []): void
    {
        self::assertSame(Command::SUCCESS, $this->console([
            'command' => 'site:create',
            'slug' => $slug,
            '--domain' => $slug . '.example',
            '--db' => 'sqlite:///' . $this->database($slug),
            '--owner-type' => 'organization',
            '--locale' => 'en-GB',
            '--admin-email' => 'ada@example.org',
            '--admin-first-name' => 'Ada',
            '--admin-last-name' => 'Lovelace',
            ...$options,
        ]), $this->stderr);
    }

    /**
     * The migration's record goes, its table stays: running it again fails until the table is dropped.
     */
    private function forgetAuthMigration(string $slug): void
    {
        $this->connection($slug)->delete('migration_versions', ['version' => self::AUTH_MIGRATION]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(array $input): int
    {
        $application = $this->kernel()->console();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $status = $tester->run($input, ['interactive' => false, 'capture_stderr_separately' => true]);
        $this->stdout = $tester->getDisplay();
        $this->stderr = $tester->getErrorOutput();

        return $status;
    }

    private function kernel(): Kernel
    {
        return Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]);
    }

    private function database(string $slug): string
    {
        @mkdir($this->project->path() . '/sites', 0o777, true);

        return $this->project->path() . '/sites/' . $slug . '.sqlite';
    }

    private function site(string $slug): Site
    {
        return Services::get($this->kernel()->container(), SiteRepository::class)->find($slug) ?? throw new \LogicException($slug);
    }

    private function services(string $slug): \Psr\Container\ContainerInterface
    {
        return Services::get($this->kernel()->container(), SiteContainerFactory::class)->forSite($this->site($slug));
    }

    private function connection(string $slug): Connection
    {
        return Services::get($this->services($slug), Connection::class);
    }

    private function register(string $slug, string $encryptedDsn, SiteStatus $status = SiteStatus::Enabled): void
    {
        $site = SiteFixture::site($slug, [$slug . '.example'], $status);
        $sites = Services::get($this->kernel()->container(), SiteRepository::class);
        $sites->save(new Site($site->id, $site->slug, $site->name, $status, $site->ownerType, $site->domains, $encryptedDsn, $site->storage, $site->defaultLocale, $site->locales, $site->defaultTimezone, $site->createdAt));
    }
}
