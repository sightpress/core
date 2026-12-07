<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Module;

use Acme\Events\EventsModule;
use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Module\LoadedModule;
use SightPress\Core\Module\ModuleAssetFolder;
use SightPress\Core\Tests\Support\FakeModule;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\ModuleInterface;

#[CoversClass(ModuleAssetFolder::class)]
#[UsesClass(LoadedModule::class)]
final class ModuleAssetFolderTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../../Fixtures/modules/acme-events';

    public function testAnExternalModuleServesTheAssetsFolderOfItsPackage(): void
    {
        $folder = ModuleAssetFolder::of(self::loaded(new EventsModule(), 'acme/events'));

        self::assertNotNull($folder);
        self::assertSame(realpath(self::FIXTURE . '/assets'), $folder->directory);
        self::assertSame('', $folder->version, 'Composer does not list the fixture package');
    }

    public function testTheVersionComesFromComposer(): void
    {
        $folder = ModuleAssetFolder::of(self::loaded(new EventsModule(), 'sightpress/module-interface'));

        self::assertNotNull($folder);
        self::assertSame(InstalledVersions::getReference('sightpress/module-interface') ?? InstalledVersions::getPrettyVersion('sightpress/module-interface'), $folder->version);
    }

    public function testCoresOwnModulesAndPackagesWithoutAnAssetsFolderHaveNone(): void
    {
        self::assertNull(ModuleAssetFolder::of(self::loaded(new EventsModule(), 'acme/events', external: false)));
        // FakeModule's package is core, which has no assets/ folder at its root.
        self::assertNull(ModuleAssetFolder::of(self::loaded(new FakeModule('acme.fake'), 'acme/fake')));
    }

    public function testAClassOutsideAnyPackageHasNone(): void
    {
        $directory = new TemporaryDirectory();
        try {
            $file = $directory->write('loose/LooseModule.php', <<<'PHP'
                <?php
                return new class implements \SightPress\Module\ModuleInterface {
                    public function manifest(): \SightPress\Module\ModuleManifest
                    {
                        return new \SightPress\Module\ModuleManifest('acme.loose', '1.0.0');
                    }

                    public function register(\SightPress\Module\ModuleRegistrar $registrar): void
                    {
                    }
                };
                PHP);
            $module = require $file;
            self::assertInstanceOf(ModuleInterface::class, $module);

            self::assertNull(ModuleAssetFolder::of(self::loaded($module, 'acme/loose')));
        } finally {
            $directory->remove();
        }
    }

    /**
     * @param non-empty-string $source
     */
    private static function loaded(ModuleInterface $module, string $source, bool $external = true): LoadedModule
    {
        return new LoadedModule($module, $module->manifest(), $source, external: $external);
    }
}
