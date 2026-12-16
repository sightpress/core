<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Command;

use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Cache\PageCachePurger;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;
use Throwable;

/**
 * `maintenance:off [--site=]` (H-4.2): every site, or one, opens again, with its page cache cleared so nobody gets a
 * page kept from before. Without `--site`, this server's health check passes again too (`maintenance:on --drain`).
 * Recorded in each site's audit log, by the command line.
 */
final readonly class MaintenanceOffCommand implements Command
{
    public function __construct(
        private MaintenanceSites $sites,
        private SiteMaintenance $maintenance,
        private SiteContainerFactory $containers,
    ) {
    }

    public function name(): string
    {
        return 'maintenance:off';
    }

    public function description(): string
    {
        return 'Ends maintenance mode for every site, or one, and clears their page cache.';
    }

    public function parameters(): array
    {
        return [new CommandParameter('site', 'Only this site (its slug).', CommandParameterType::Option)];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $sites = $this->sites->chosen($input, $output);
        if ($sites === null) {
            return self::INVALID;
        }
        $failed = false;
        foreach ($sites as $site) {
            try {
                $this->maintenance->off($site);
                $container = $this->containers->forSite($site);
                Services::get($container, PageCachePurger::class)->purgeSite();
                Services::get($container, AuditTrail::class)->record(new AuditRecord('site.maintenance_off', 'Turned maintenance mode off.', null, 'site', null, ['via' => 'cli']));
                $output->line(sprintf('%s: maintenance mode off, page cache cleared.', $site->slug));
            } catch (Throwable $exception) {
                $failed = true;
                $output->error(sprintf('%s: maintenance mode could not be turned off: %s', $site->slug, $exception->getMessage()));
            } finally {
                $this->containers->evict($site->slug);
            }
        }
        if (trim((string) $input->option('site')) === '' && $this->maintenance->drained()) {
            try {
                $this->maintenance->undrain();
                $output->line('This server is no longer drained: its health check passes again.');
            } catch (Throwable $exception) {
                $failed = true;
                $output->error($exception->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
