<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

/**
 * The static files of the external modules that are on for a site (ADR-0100): `asset('modules/<module id>/js/x.js')`
 * in a module's template is served from that module's `assets/` folder, with the same headers as theme files.
 */
final readonly class ModuleAssets
{
    /** Prefix of a module's files in `asset()` paths and under `/assets/`. */
    public const string PREFIX = 'modules/';

    /**
     * @param array<string, string> $folders  absolute `assets/` folder by module id
     * @param array<string, string> $versions installed package version by module id
     */
    public function __construct(
        private array $folders = [],
        private array $versions = [],
    ) {
    }

    /**
     * The folder of a module's files, or null when no module that is on has one under that id.
     */
    public function folder(string $module): ?string
    {
        return $this->folders[$module] ?? null;
    }

    /**
     * The modules' versions in one string, for the version of `asset()` addresses: empty when no module has files,
     * so sites without them keep the addresses they had.
     */
    public function version(): string
    {
        if ($this->folders === []) {
            return '';
        }
        $versions = $this->versions;
        ksort($versions);

        return implode(',', array_map(static fn (string $id, string $version): string => $id . '@' . $version, array_keys($versions), $versions));
    }
}
