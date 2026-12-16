<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Site\Maintenance;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Site\Maintenance\MaintenanceState;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestProject;
use Symfony\Component\Console\Tester\ApplicationTester;

#[CoversClass(SiteMaintenance::class)]
#[CoversClass(MaintenanceState::class)]
#[UsesNamespace('SightPress\Core')]
final class SiteMaintenanceTest extends TestCase
{
    private TestProject $project;

    protected function setUp(): void
    {
        $this->project = new TestProject();
    }

    protected function tearDown(): void
    {
        @chmod($this->project->path() . '/var/maintenance', 0o775);
        $this->project->remove();
    }

    public function testTheFlagIsARowInTheSitesDatabaseWhenSignInsAreShared(): void
    {
        [$maintenance, $site] = $this->maintenance('database');

        self::assertNull($maintenance->state($site));
        $state = $maintenance->on($site, '  Back at noon.  ');
        self::assertSame('Back at noon.', $state->message);
        self::assertEquals($state, $maintenance->state($site));
        self::assertFileDoesNotExist($this->project->path() . '/var/maintenance/demo.json');

        $blank = $maintenance->on($site, ' ');
        self::assertNull($blank->message, 'a blank message is the standard one');
        self::assertEquals($blank, $maintenance->state($site));
        self::assertEquals($blank, $maintenance->state($site, $this->siteContainer($site)), 'read through the container a request has');
        $maintenance->off($site);
        self::assertNull($maintenance->state($site));
        $maintenance->off($site);
    }

    public function testDrainingIsAFileOnThisServer(): void
    {
        [$maintenance] = $this->maintenance('database');
        $file = $this->project->path() . '/' . SiteMaintenance::DRAIN_FILE;

        self::assertFalse($maintenance->drained());
        $maintenance->drain();
        self::assertFileExists($file);
        self::assertTrue($maintenance->drained());
        $maintenance->drain();
        chmod(dirname($file), 0o555);
        try {
            $maintenance->undrain();
            self::fail('The drain flag was removed from a read-only folder.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('can\'t be removed', $exception->getMessage());
        }
        chmod(dirname($file), 0o775);
        $maintenance->undrain();
        self::assertFalse($maintenance->drained());
        $maintenance->undrain();

        rmdir(dirname($file));
        touch(dirname($file));
        $this->expectExceptionMessage('can\'t be written');
        $maintenance->drain();
    }

    public function testTheFlagIsAFileOnASingleServer(): void
    {
        [$maintenance, $site] = $this->maintenance('files');
        $file = $this->project->path() . '/var/maintenance/demo.json';

        self::assertNull($maintenance->state($site));
        $maintenance->on($site);
        self::assertFileExists($file);
        self::assertEquals(new MaintenanceState(new DateTimeImmutable('2026-12-16T10:00:00+00:00')), $maintenance->state($site));
        $maintenance->off($site);
        self::assertFileDoesNotExist($file);
        $maintenance->off($site);
    }

    public function testAFlagThatCantBeWrittenOrRemovedIsAnError(): void
    {
        [$maintenance, $site] = $this->maintenance('files');
        $folder = $this->project->path() . '/var/maintenance';

        $maintenance->on($site);
        chmod($folder, 0o555);
        try {
            $maintenance->off($site);
            self::fail('The flag was removed from a read-only folder.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('can\'t be removed', $exception->getMessage());
        }
        chmod($folder, 0o775);
        unlink($folder . '/demo.json');
        mkdir($folder . '/demo.json');
        try {
            $maintenance->on($site);
            self::fail('The flag was written over a folder.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('can\'t be written', $exception->getMessage());
        }
        rmdir($folder . '/demo.json');
        rmdir($folder);
        touch($folder);
        $this->expectExceptionMessage('can\'t be made');
        $maintenance->on($site);
    }

    public function testAStateThatCantBeReadStillMeansMaintenance(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00+00:00');

        self::assertEquals(new MaintenanceState($now), MaintenanceState::fromJson('{not json', $now));
        self::assertEquals(new MaintenanceState($now), MaintenanceState::fromJson('"on"', $now));
        self::assertEquals(new MaintenanceState($now), MaintenanceState::fromJson('{"since":"yesterday","message":"  "}', $now));
        $state = new MaintenanceState(new DateTimeImmutable('2026-12-15T08:30:00+01:00'), 'Back soon – até já.');
        self::assertEquals($state, MaintenanceState::fromJson($state->toJson(), $now));
    }

    private function siteContainer(Site $site): \Psr\Container\ContainerInterface
    {
        return Services::get(Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET])->container(), SiteContainerFactory::class)->forSite($site);
    }

    /**
     * @return array{SiteMaintenance, Site}
     */
    private function maintenance(string $store): array
    {
        $this->project->remove();
        $this->project = new TestProject(['session' => ['store' => $store]]);
        $environment = ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET];
        $application = Kernel::boot($this->project->path(), $environment)->console();
        $application->setAutoExit(false);
        new ApplicationTester($application)->run([
            'command' => 'site:create', 'slug' => 'demo', '--domain' => 'demo.example', '--db' => 'sqlite:///' . $this->project->path() . '/sites/demo.sqlite',
            '--owner-type' => 'organization', '--locale' => 'en-GB', '--admin-email' => 'ada@example.org', '--admin-first-name' => 'Ada', '--admin-last-name' => 'Lovelace',
        ], ['interactive' => false]);
        $kernel = Kernel::boot($this->project->path(), $environment);
        $site = Services::get($kernel->container(), SiteRepository::class)->find('demo') ?? throw new \LogicException('demo');

        return [new SiteMaintenance($kernel->config(), Services::get($kernel->container(), SiteContainerFactory::class), new FixedClock(new DateTimeImmutable('2026-12-16T10:00:00+00:00'))), $site];
    }
}
