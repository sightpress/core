<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Site\Command;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Crypto\SecretBox;
use SightPress\Core\Kernel;
use SightPress\Core\Site\Command\MaintenanceOffCommand;
use SightPress\Core\Site\Command\MaintenanceOnCommand;
use SightPress\Core\Site\Command\MaintenanceSites;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\SiteStatus;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Module\Console\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

#[CoversClass(MaintenanceOnCommand::class)]
#[CoversClass(MaintenanceOffCommand::class)]
#[CoversClass(MaintenanceSites::class)]
#[UsesNamespace('SightPress\Core')]
final class MaintenanceCommandsTest extends TestCase
{
    private TestProject $project;

    private string $stdout = '';

    private string $stderr = '';

    protected function setUp(): void
    {
        $this->project = new TestProject();
    }

    protected function tearDown(): void
    {
        @chmod($this->project->path() . '/var/maintenance', 0o775);
        $this->project->remove();
    }

    public function testTurnsEverySiteOrOneOnAndOffAndRecordsIt(): void
    {
        $this->create('demo');
        $this->create('blog');
        $this->register('gone', SiteStatus::Deleted);

        self::assertSame(Command::INVALID, $this->console(['command' => 'maintenance:on', '--site' => 'ghost']));
        self::assertSame("There is no site \"ghost\". See the sites with site:list.\n", $this->stderr);
        self::assertSame(Command::INVALID, $this->console(['command' => 'maintenance:off', '--site' => 'gone']));

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:on', '--message' => 'Back by noon.']));
        self::assertSame("blog: maintenance mode on. Visitors get the maintenance page until maintenance:off.\ndemo: maintenance mode on. Visitors get the maintenance page until maintenance:off.\n", $this->stdout);
        self::assertSame('Back by noon.', $this->maintenance()->state($this->site('demo'))?->message);

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:off', '--site' => 'blog']));
        self::assertSame("blog: maintenance mode off, page cache cleared.\n", $this->stdout);
        self::assertNull($this->maintenance()->state($this->site('blog')));
        self::assertNotNull($this->maintenance()->state($this->site('demo')));

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:off']));
        self::assertNull($this->maintenance()->state($this->site('demo')));
        self::assertSame(
            [['site.maintenance_on', 'Turned maintenance mode on.', '{"via":"cli","message":"Back by noon."}'], ['site.maintenance_off', 'Turned maintenance mode off.', '{"via":"cli"}']],
            $this->connection('demo')->fetchAllNumeric("SELECT event_action, summary, details FROM audit_log WHERE event_action LIKE 'site.maintenance%' ORDER BY id"),
        );
    }

    public function testDrainingTakesThisServerOutUntilEveryoneIsBack(): void
    {
        $this->create('demo');

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:on', '--drain' => true]));
        self::assertStringEndsWith("This server is drained: its health check fails until maintenance:off, so a load balancer stops sending it visitors.\n", $this->stdout);
        self::assertTrue($this->maintenance()->drained());

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:off', '--site' => 'demo']));
        self::assertTrue($this->maintenance()->drained(), 'one site back doesn\'t bring the server back');
        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:off']));
        self::assertStringEndsWith("This server is no longer drained: its health check passes again.\n", $this->stdout);
        self::assertFalse($this->maintenance()->drained());
        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:off']));
        self::assertStringNotContainsString('drained', $this->stdout);
    }

    public function testASiteOrAFlagThatCantBeChangedIsReportedAndTheOthersGoOn(): void
    {
        $this->create('demo');
        $this->register('broken', SiteStatus::Enabled, new SecretBox('another-secret-0123456789abcdef0123456789')->encrypt('sqlite:///x'));
        $folder = $this->project->path() . '/var/maintenance';
        touch(dirname($folder) . '/maintenance');

        self::assertSame(Command::FAILURE, $this->console(['command' => 'maintenance:on', '--drain' => true]));
        self::assertStringStartsWith('broken: maintenance mode could not be turned on: ', $this->stderr);
        self::assertStringContainsString('The drain flag', $this->stderr);
        self::assertStringContainsString("demo: maintenance mode on.", $this->stdout);

        unlink($folder);
        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:on', '--site' => 'demo', '--drain' => true]));
        chmod($folder, 0o555);
        self::assertSame(Command::FAILURE, $this->console(['command' => 'maintenance:off']));
        self::assertStringStartsWith('broken: maintenance mode could not be turned off: ', $this->stderr);
        self::assertStringContainsString('The drain flag', $this->stderr);
        self::assertStringContainsString("demo: maintenance mode off, page cache cleared.\n", $this->stdout);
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

    private function create(string $slug): void
    {
        @mkdir($this->project->path() . '/sites', 0o777, true);
        self::assertSame(Command::SUCCESS, $this->console([
            'command' => 'site:create', 'slug' => $slug, '--domain' => $slug . '.example', '--db' => 'sqlite:///' . $this->project->path() . '/sites/' . $slug . '.sqlite',
            '--owner-type' => 'organization', '--locale' => 'en-GB', '--admin-email' => 'ada@example.org', '--admin-first-name' => 'Ada', '--admin-last-name' => 'Lovelace',
        ]), $this->stderr);
    }

    private function register(string $slug, SiteStatus $status, ?string $dsn = null): void
    {
        $site = SiteFixture::site($slug, [$slug . '.example'], $status);
        Services::get($this->kernel()->container(), SiteRepository::class)->save(new Site($site->id, $site->slug, $site->name, $status, $site->ownerType, $site->domains, $dsn ?? $site->databaseDsn, $site->storage, $site->defaultLocale, $site->locales, $site->defaultTimezone, $site->createdAt));
    }

    private function kernel(): Kernel
    {
        return Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]);
    }

    private function maintenance(): SiteMaintenance
    {
        return Services::get($this->kernel()->container(), SiteMaintenance::class);
    }

    private function site(string $slug): Site
    {
        return Services::get($this->kernel()->container(), SiteRepository::class)->find($slug) ?? throw new \LogicException($slug);
    }

    private function connection(string $slug): Connection
    {
        return Services::get(Services::get($this->kernel()->container(), SiteContainerFactory::class)->forSite($this->site($slug)), Connection::class);
    }
}
