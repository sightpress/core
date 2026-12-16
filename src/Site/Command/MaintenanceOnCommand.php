<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Command;

use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;
use Throwable;

/**
 * `maintenance:on [--site=] [--message=] [--drain]` (H-4.2): every site, or one, answers every request with its
 * maintenance page until `maintenance:off`: `503` with `Retry-After`, in the site's language, never cached or
 * indexed. Nobody can sign in or change anything meanwhile, admins neither. `--drain` also makes this server's health
 * check fail, so a load balancer takes it out. Recorded in each site's audit log, by the command line.
 */
final readonly class MaintenanceOnCommand implements Command
{
    public function __construct(
        private MaintenanceSites $sites,
        private SiteMaintenance $maintenance,
        private SiteContainerFactory $containers,
    ) {
    }

    public function name(): string
    {
        return 'maintenance:on';
    }

    public function description(): string
    {
        return 'Puts every site, or one, in maintenance mode: visitors get a page saying it is being updated.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('site', 'Only this site (its slug).', CommandParameterType::Option),
            new CommandParameter('message', 'A sentence to add to the maintenance page, for example when you expect to be back.', CommandParameterType::Option),
            new CommandParameter('drain', 'Also make this server\'s health check fail, so a load balancer stops sending it visitors.', CommandParameterType::Flag),
        ];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $sites = $this->sites->chosen($input, $output);
        if ($sites === null) {
            return self::INVALID;
        }
        $message = $input->option('message');
        $failed = false;
        foreach ($sites as $site) {
            try {
                $state = $this->maintenance->on($site, $message);
                Services::get($this->containers->forSite($site), AuditTrail::class)->record(new AuditRecord(
                    'site.maintenance_on',
                    'Turned maintenance mode on.',
                    null,
                    'site',
                    null,
                    ['via' => 'cli', 'message' => $state->message ?? ''],
                ));
                $output->line(sprintf('%s: maintenance mode on. Visitors get the maintenance page until maintenance:off.', $site->slug));
            } catch (Throwable $exception) {
                $failed = true;
                $output->error(sprintf('%s: maintenance mode could not be turned on: %s', $site->slug, $exception->getMessage()));
            } finally {
                $this->containers->evict($site->slug);
            }
        }
        if ($input->flag('drain')) {
            try {
                $this->maintenance->drain();
                $output->line('This server is drained: its health check fails until maintenance:off, so a load balancer stops sending it visitors.');
            } catch (Throwable $exception) {
                $failed = true;
                $output->error($exception->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
