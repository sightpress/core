<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Privacy;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestDatabases;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Core\User\UserRepository;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * An account is erased on a site made with `site:create`, where the optional modules that were never turned on (the
 * assistant) have no tables: only modules that are on, or were on and kept their data, are asked to erase (GD-4,
 * found by the 0.6 journeys, Q-2).
 */
#[CoversNothing]
final class ErasureOnNewSiteTest extends TestCase
{
    private TestProject $project;

    protected function setUp(): void
    {
        $this->project = new TestProject();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testAnAccountIsErasedAtOnceOnANewSite(): void
    {
        $this->console([
            'command' => 'site:create',
            'slug' => 'demo',
            '--domain' => 'demo.example',
            '--db' => TestDatabases::dsn('demo', $this->project->path() . '/sites', create: false),
            '--create-db' => true,
            '--owner-type' => 'organization',
            '--locale' => 'en-GB',
            '--admin-email' => 'ada@example.org',
            '--admin-first-name' => 'Ada',
            '--admin-last-name' => 'Lovelace',
            '--with-demo-content' => true,
        ]);
        $kernel = $this->kernel();
        $site = Services::get($kernel->container(), SiteRepository::class)->find('demo');
        self::assertNotNull($site);
        $modules = Services::get($kernel->container(), SiteModules::class);
        self::assertFalse($modules->hasData($site, 'assistant'), 'the assistant was never on, so it has no tables');

        $output = $this->console(['command' => 'site:user:erase', 'slug' => 'demo', 'email' => 'max@example.org', '--now' => true]);

        self::assertStringNotContainsString('max@example.org', $output);
        $services = Services::get($this->kernel()->container(), SiteContainerFactory::class)->forSite($site);
        self::assertNull(Services::get($services, UserRepository::class)->findByEmail('max@example.org'), 'erased, not waiting for a retry');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(array $input): string
    {
        $application = $this->kernel()->console();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run($input, ['interactive' => false, 'capture_stderr_separately' => true]), $tester->getDisplay() . $tester->getErrorOutput());

        return $tester->getDisplay();
    }

    private function kernel(): Kernel
    {
        return Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]);
    }
}
