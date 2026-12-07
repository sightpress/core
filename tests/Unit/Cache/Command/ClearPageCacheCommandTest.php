<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache\Command;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\Command\ClearPageCacheCommand;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tests\Support\ArrayCommandInput;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingOutput;
use SightPress\Module\Console\Command;

#[CoversClass(ClearPageCacheCommand::class)]
#[UsesNamespace('SightPress\Core')]
final class ClearPageCacheCommandTest extends TestCase
{
    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('cache_clear');
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testClearsTheSitesCacheAndRecordsItForTheCommandLine(): void
    {
        $output = new RecordingOutput();
        $command = $this->command();

        self::assertSame(Command::SUCCESS, $command->run(new ArrayCommandInput(['slug' => ' demo ']), $output));

        self::assertSame(['Cleared the page cache of Demo. Each page is made again the next time someone visits it.'], $output->lines);
        self::assertSame(['site:cache:clear', 1], [$command->name(), count($command->parameters())]);
        self::assertNotSame('', $command->description());
        $logged = Services::get($this->site->container(), Connection::class)->fetchOne("SELECT COUNT(*) FROM audit_log WHERE event_action = 'cache.cleared' AND actor_id IS NULL");
        self::assertSame(1, is_numeric($logged) ? (int) $logged : 0);
    }

    public function testRefusesASiteThatDoesNotExist(): void
    {
        $output = new RecordingOutput();

        self::assertSame(Command::FAILURE, $this->command()->run(new ArrayCommandInput(['slug' => 'shop']), $output));
        self::assertSame(['There is no site "shop". See the sites with site:list.'], $output->errors);
    }

    private function command(): ClearPageCacheCommand
    {
        $tenant = $this->site->kernel->container();

        return new ClearPageCacheCommand(Services::get($tenant, SiteRepository::class), Services::get($tenant, SiteContainerFactory::class));
    }
}
