<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Maintenance;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\DbalSiteSettings;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\TenantConfig;

/**
 * Whether a site is in maintenance (gap 2 of stage 7): while `upgrade` runs, or after it failed for the site.
 *
 * With `session.store` set to `files` (a single server) the flag is a file in `var/maintenance/`, so a request reads
 * no database to find out; otherwise it is a row in the site's own `site_settings` table, so every app server sees
 * it at once. The site's database is never left without that table: it is made by the first migration of every site.
 */
final readonly class SiteMaintenance
{
    public const string SETTING = 'maintenance';

    public function __construct(
        private TenantConfig $config,
        private SiteContainerFactory $containers,
        private ClockInterface $clock,
    ) {
    }

    public function on(Site $site, ?string $message = null): MaintenanceState
    {
        $message = $message === null || trim($message) === '' ? null : trim($message);
        $state = new MaintenanceState($this->clock->now(), $message);
        if ($this->inFiles()) {
            $file = $this->file($site);
            $folder = dirname($file);
            if (!is_dir($folder) && !@mkdir($folder, 0o775, true) && !is_dir($folder)) {
                throw new RuntimeException(sprintf('The folder for the maintenance flags (%s) can\'t be made.', $folder));
            }
            if (@file_put_contents($file, $state->toJson(), LOCK_EX) === false) {
                throw new RuntimeException(sprintf('The maintenance flag %s can\'t be written.', $file));
            }

            return $state;
        }
        new DbalSiteSettings($this->connection($site))->set(self::SETTING, $state->toJson());

        return $state;
    }

    public function off(Site $site): void
    {
        if ($this->inFiles()) {
            $file = $this->file($site);
            if (is_file($file) && !@unlink($file)) {
                throw new RuntimeException(sprintf('The maintenance flag %s can\'t be removed.', $file));
            }

            return;
        }
        $this->connection($site)->delete(DbalSiteSettings::TABLE, ['setting_key' => self::SETTING]);
    }

    /**
     * The site's maintenance, or null when it is open.
     */
    public function state(Site $site): ?MaintenanceState
    {
        if ($this->inFiles()) {
            $file = $this->file($site);
            $json = is_file($file) ? @file_get_contents($file) : false;

            return $json === false ? null : MaintenanceState::fromJson($json, $this->clock->now());
        }
        $json = new DbalSiteSettings($this->connection($site))->get(self::SETTING);

        return $json === null ? null : MaintenanceState::fromJson($json, $this->clock->now());
    }

    private function inFiles(): bool
    {
        return $this->config->sessionStore === TenantConfig::SESSION_FILES;
    }

    private function file(Site $site): string
    {
        return $this->config->projectDir . '/var/maintenance/' . $site->slug . '.json';
    }

    private function connection(Site $site): Connection
    {
        return Services::get($this->containers->forSite($site), Connection::class);
    }
}
