<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Site;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Site\Command\CheckRegistryCommand;
use SightPress\Core\Site\Command\UpgradeRegistryCommand;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Site\DbalSiteSettings;
use SightPress\Core\Site\SiteModule;

#[CoversClass(SiteModule::class)]
#[UsesNamespace('SightPress\Core\Module')]
#[UsesNamespace('SightPress\Core\Site')]
final class SiteModuleTest extends TestCase
{
    public function testIsRequiredAndRegistersTheRegistryCommands(): void
    {
        $module = new SiteModule();
        $registry = ModuleRegistry::register(
            new ModuleLoader('0.2.0')->catalogue([new ModuleCandidate($module, 'sightpress/core')])->resolve(new ModuleSelection()),
        );

        self::assertSame('site', $module->manifest()->id);
        self::assertTrue($module->manifest()->required);
        self::assertSame(
            [
                CheckRegistryCommand::class,
                UpgradeRegistryCommand::class,
                \SightPress\Core\Site\Command\CreateSiteCommand::class,
                \SightPress\Core\Site\Command\ListSitesCommand::class,
                \SightPress\Core\Site\Command\EnableSiteCommand::class,
                \SightPress\Core\Site\Command\DisableSiteCommand::class,
                \SightPress\Core\Site\Command\ArchiveSiteCommand::class,
                \SightPress\Core\Site\Command\DeleteSiteCommand::class,
                \SightPress\Core\Site\Command\PurgeSiteCommand::class,
                \SightPress\Core\Site\Command\MigrateSitesCommand::class,
                \SightPress\Core\Tenant\Upgrade\UpgradeCommand::class,
                \SightPress\Core\Site\Command\MaintenanceOnCommand::class,
                \SightPress\Core\Site\Command\MaintenanceOffCommand::class,
                \SightPress\Core\Site\Command\ChangeSiteDatabaseCommand::class,
            \SightPress\Core\Site\Command\SiteStorageS3Command::class,
            \SightPress\Core\Site\Command\SiteStorageMigrateCommand::class,
            \SightPress\Core\Site\Command\SiteStorageProvisionCommand::class,
                \SightPress\Core\Site\Command\AddSiteLocaleCommand::class,
                \SightPress\Core\Site\Command\RemoveSiteLocaleCommand::class,
                \SightPress\Core\Site\Command\DefaultSiteLocaleCommand::class,
                \SightPress\Core\Site\Command\RunScheduleCommand::class,
                \SightPress\Core\Site\Command\ClearCacheCommand::class,
                \SightPress\Core\Template\Command\CheckTranslationsCommand::class,
                \SightPress\Core\Tenant\Serve\ServeCommand::class,
            ],
            array_map(static fn ($registered) => $registered->item, $registry->commands()),
        );
        self::assertSame('SightPress\Core\Site\Migrations', $registry->migrations()[0]->item->namespace());
        self::assertSame(
            ['site.description', 'site.legal_name', 'site.contact_email', 'site.phone', 'site.address', 'site.same_as'],
            array_map(static fn ($registered) => $registered->item->key, $registry->settings()),
        );
        self::assertSame([
            [\SightPress\Module\Event\SettingsChanged::class, \SightPress\Core\Site\DisplayChanged::class],
            [\SightPress\Core\Site\Contract\ScheduleDue::class, \SightPress\Core\Site\ForgetExpiredSessions::class],
        ], array_map(static fn ($l) => [$l->item->event, $l->item->listener], $registry->listeners()));
        self::assertTrue($registry->services()[SiteSettings::class]->item->public);
        self::assertTrue($registry->services()[\SightPress\Core\Site\Contract\SiteLanguages::class]->item->public);
        self::assertSame(\SightPress\Core\Site\CachedSiteSettings::class, $registry->services()[SiteSettings::class]->item->class);
    }
}
