<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Upgrade;

use Closure;
use Composer\InstalledVersions;
use Composer\Semver\Semver;

/**
 * What is installed here, for `upgrade` (H-4.1): core's version, a fingerprint of every installed package (core,
 * themes, modules and their libraries), which changes with any `composer install` or `update` that changed one, and
 * whether this PHP has the version and extensions core needs.
 */
final readonly class Installation
{
    /** @var Closure(string): bool */
    private Closure $loaded;

    /**
     * @param string|null                $version     core's version (default: as Composer installed it)
     * @param string|null                $fingerprint (default: from Composer's list of installed packages)
     * @param array<string, string>|null $requires    core's `require` (default: from its `composer.json`)
     * @param string                     $php         the running PHP's version
     * @param (Closure(string): bool)|null $loaded    whether an extension is loaded
     */
    public function __construct(
        private ?string $version = null,
        private ?string $fingerprint = null,
        private ?array $requires = null,
        private string $php = PHP_VERSION,
        ?Closure $loaded = null,
    ) {
        $this->loaded = $loaded ?? extension_loaded(...);
    }

    public function version(): string
    {
        return $this->version ?? InstalledVersions::getPrettyVersion('sightpress/core') ?? 'unknown';
    }

    public function fingerprint(): string
    {
        return $this->fingerprint ?? hash('xxh128', serialize(array_map(
            static fn (array $set): array => array_map(static fn (array $package): ?string => $package['reference'] ?? $package['version'] ?? null, $set['versions']),
            InstalledVersions::getAllRawData(),
        )));
    }

    /**
     * What this PHP lacks that core needs, one plain sentence each.
     *
     * @return list<string>
     */
    public function platformProblems(): array
    {
        $problems = [];
        foreach ($this->requires() as $package => $constraint) {
            if ($package === 'php' && !Semver::satisfies($this->php, $constraint)) {
                $problems[] = sprintf('SightPress %s needs PHP %s, and this is PHP %s.', $this->version(), $constraint, $this->php);
            } elseif (str_starts_with($package, 'ext-') && !($this->loaded)(substr($package, 4))) {
                $problems[] = sprintf('SightPress %s needs PHP\'s %s extension, which is not installed.', $this->version(), substr($package, 4));
            }
        }

        return $problems;
    }

    /**
     * @return array<string, string>
     */
    private function requires(): array
    {
        if ($this->requires !== null) {
            return $this->requires;
        }
        $file = InstalledVersions::getInstallPath('sightpress/core') . '/composer.json';
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $requires = [];
        foreach (is_array($json) && is_array($json['require'] ?? null) ? $json['require'] : [] as $package => $constraint) {
            if (is_string($constraint)) {
                $requires[(string) $package] = $constraint;
            }
        }

        return $requires;
    }
}
