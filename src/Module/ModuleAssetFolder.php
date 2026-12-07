<?php

declare(strict_types=1);

namespace SightPress\Core\Module;

use Composer\InstalledVersions;
use ReflectionClass;

/**
 * The static files of an external module: the `assets/` folder of its Composer package, next to `composer.json`
 * (ADR-0100). Core serves them under `/assets/modules/<module id>/` with the same headers as theme files, and their
 * package version goes into the `?v=` of `asset()` addresses, so an updated module's files reach browsers at once.
 * Core's own modules keep their files in core's `resources/assets` and need none.
 */
final readonly class ModuleAssetFolder
{
    /**
     * @param non-empty-string $directory absolute path of the `assets/` folder
     * @param string           $version   the package's installed version (a commit reference when there is one);
     *                                    empty when Composer doesn't list the package
     */
    public function __construct(
        public string $directory,
        public string $version,
    ) {
    }

    /**
     * The folder of an external module whose package has one; null for core's own modules and for packages without
     * an `assets/` folder. The package is the nearest folder with a `composer.json` above the module's class file.
     */
    public static function of(LoadedModule $module): ?self
    {
        if (!$module->external) {
            return null;
        }
        $directory = dirname((string) new ReflectionClass($module->module)->getFileName());
        while (!is_file($directory . '/composer.json')) {
            $parent = dirname($directory);
            if ($parent === $directory) {
                return null;
            }
            $directory = $parent;
        }
        $assets = realpath($directory . '/assets');
        if ($assets === false || !is_dir($assets)) {
            return null;
        }

        $installed = InstalledVersions::isInstalled($module->source);

        return new self($assets, $installed ? (InstalledVersions::getReference($module->source) ?? (string) InstalledVersions::getPrettyVersion($module->source)) : '');
    }
}
