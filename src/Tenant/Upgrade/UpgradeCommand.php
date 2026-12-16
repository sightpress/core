<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Upgrade;

use Closure;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Assistant\AssistantModule;
use SightPress\Core\Assistant\Help\HelpIndex;
use SightPress\Core\Cache\SitePageCachePurger;
use SightPress\Core\Cli\CollectedOutput;
use SightPress\Core\Cli\GivenCommandInput;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Media\Command\SystemCheckCommand;
use SightPress\Core\Module\ModulePolicy;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\SiteModuleStore;
use SightPress\Core\Search\Contract\SearchPage;
use SightPress\Core\Search\SearchIndex;
use SightPress\Core\Site\Command\ClearCacheCommand;
use SightPress\Core\Site\Contract\SiteMigrated;
use SightPress\Core\Site\DbalSiteSettings;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteMigrator;
use SightPress\Core\Tenant\SiteRegistryException;
use SightPress\Core\Tenant\SiteRegistryUpgrader;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\SiteStatus;
use SightPress\Core\Theme\Command\PublishThemeAssetsCommand;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;
use Throwable;

/**
 * `upgrade [--dry-run] [--site=] [--yes] [--skip-check] [--stop-on-error]`: takes every site to the installed version in one run
 * (H-4.1, stage-7 gaps 1–3), after `composer install` or `composer update` put the new code in place. In order:
 *
 * 1. checks: PHP and its extensions, and `system:check` (any problem stops it before anything changes; `--skip-check`
 *    leaves out `system:check`, whose limits are the web server's and can differ on the command line);
 * 2. the site registry's format (`site:registry:upgrade`);
 * 3. maintenance mode on for each site with something to do, and the cache folder emptied (`cache:clear`);
 * 4. for each of those sites: its migrations and set-up (`site:migrate`), the search index if its format changed,
 *    and its page cache;
 * 5. the themes' files (`theme:publish-assets`) and, when a site has the assistant on, a check of its help index;
 * 6. for each site that went through: the versions written in its database, an audit record, maintenance mode off.
 *
 * A site whose step fails stays in maintenance mode and the others go on (or, with `--stop-on-error`, the rest
 * wait, also in maintenance mode); running `upgrade` again finishes them. A site with nothing to do is left alone,
 * so a second run changes nothing. `--dry-run` lists what would be done and changes nothing. Unless `--yes` says a
 * backup was made, it stops after the checks with a reminder: there are no down migrations, and the way back is
 * the backup (gap 3). Works offline. The commands it runs can still be run one by one.
 *
 * Exit codes: 0 done (or nothing to do), 1 a site or a step failed, 2 wrong options or no `--yes`, 3 the checks
 * found a problem and nothing was changed.
 */
final readonly class UpgradeCommand implements Command
{
    public const int CHECKS_FAILED = 3;

    /** @var Closure(): float */
    private Closure $seconds;

    /**
     * @param (Closure(): float)|null $seconds a monotonic clock, in seconds, for the durations shown
     */
    public function __construct(
        private SiteRepository $sites,
        private SiteContainerFactory $containers,
        private SiteMigrator $migrator,
        private ModuleRegistry $modules,
        private ModulePolicy $policy,
        private SiteRegistryUpgrader $registry,
        private SiteMaintenance $maintenance,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private SystemCheckCommand $systemCheck,
        private ClearCacheCommand $clearCache,
        private PublishThemeAssetsCommand $publishAssets,
        private Installation $installation = new Installation(),
        private HelpIndex $helpIndex = new HelpIndex(),
        ?Closure $seconds = null,
    ) {
        $this->seconds = $seconds ?? static fn (): float => hrtime(true) / 1e9;
    }

    public function name(): string
    {
        return 'upgrade';
    }

    public function description(): string
    {
        return 'Takes every site to the installed version of SightPress: checks, migrations, search, caches and theme files, in one run.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('dry-run', 'Only list what would be done; change nothing.', CommandParameterType::Flag),
            new CommandParameter('site', 'Upgrade only this site (its slug).', CommandParameterType::Option),
            new CommandParameter('yes', 'Yes, every site\'s database and files are backed up, so the upgrade can start.', CommandParameterType::Flag),
            new CommandParameter('skip-check', 'Go on even when system:check finds problems, for example when the command line\'s PHP settings differ from the web server\'s. PHP and its extensions are still checked.', CommandParameterType::Flag),
            new CommandParameter('stop-on-error', 'Stop at the first site that fails, instead of going on with the others.', CommandParameterType::Flag),
        ];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $dryRun = $input->flag('dry-run');
        $version = $this->installation->version();
        try {
            [$from, $to] = $this->registry->versions();
        } catch (SiteRegistryException $exception) {
            $output->error($exception->getMessage());

            return self::FAILURE;
        }
        $registryPending = $from !== $to;

        $plans = [];
        if (!$registryPending) {
            $plans = $this->plans($input, $output);
            if ($plans === null) {
                return self::INVALID;
            }
            if (array_all($plans, static fn (SitePlan $plan): bool => $plan->upToDate())) {
                $output->line(sprintf('Everything is up to date with SightPress %s. Nothing to do.', $version));

                return self::SUCCESS;
            }
        }

        if ($dryRun) {
            $this->describe($plans, $from, $to, $version, $output);

            return self::SUCCESS;
        }

        $output->line(sprintf('Upgrading to SightPress %s.', $version));
        $problems = [...$this->installation->platformProblems(), ...($input->flag('skip-check') ? [] : $this->systemCheckProblems())];
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $output->error($problem);
            }
            $output->error('Nothing was changed. Fix the problems above, then run upgrade again. system:check gives the details.');

            return self::CHECKS_FAILED;
        }
        $output->line($input->flag('skip-check') ? 'Checks passed: PHP and its extensions (system:check skipped).' : 'Checks passed: PHP, its extensions and system:check.');
        if (!$input->flag('yes')) {
            $output->error('Before you upgrade, back up every site\'s database and files, the .env file and the config folder: there is no other way back (see "Back up and restore" in the documentation). Then run upgrade --yes. To see first what would be done, run upgrade --dry-run.');

            return self::INVALID;
        }

        if ($registryPending) {
            try {
                $this->registry->upgrade();
            } catch (SiteRegistryException $exception) {
                $output->error(sprintf('The site registry could not be upgraded, so nothing else was done: %s', $exception->getMessage()));

                return self::FAILURE;
            }
            $output->line(sprintf('Upgraded the site registry from format version %d to %d.', $from, $to));
            $plans = $this->plans($input, $output) ?? [];
        }

        return $this->upgrade($plans, $version, $input->flag('stop-on-error'), $output);
    }

    /**
     * @param list<SitePlan> $plans
     */
    private function upgrade(array $plans, string $version, bool $stopOnError, CommandOutput $output): int
    {
        /** @var array<string, SitePlan> $pending */
        $pending = [];
        $failed = [];
        foreach ($plans as $plan) {
            if ($plan->upToDate()) {
                $output->line(sprintf('%s: already up to date.', $plan->site->slug));
                continue;
            }
            try {
                $this->maintenance->on($plan->site);
                $pending[$plan->site->slug] = $plan;
                $output->line(sprintf('%s: maintenance mode on.', $plan->site->slug));
            } catch (Throwable $exception) {
                $failed[] = $plan->site->slug;
                $output->error(sprintf('%s: maintenance mode could not be turned on, so the site was left as it was: %s', $plan->site->slug, $exception->getMessage()));
            } finally {
                $this->containers->evict($plan->site->slug);
            }
        }
        if ($pending !== []) {
            $this->step($this->clearCache, new GivenCommandInput(), $output);
        }

        $done = [];
        foreach ($pending as $slug => $plan) {
            if ($stopOnError && $failed !== []) {
                break;
            }
            $started = ($this->seconds)();
            try {
                $this->upgradeSite($plan->site, $output);
                $done[$slug] = $plan;
                $output->line(sprintf('%s: done in %.1f s.', $slug, ($this->seconds)() - $started));
            } catch (Throwable $exception) {
                $failed[] = $slug;
                $output->error(sprintf('%s: the upgrade failed: %s. The site stays in maintenance mode: fix the problem, then run upgrade again.', $slug, rtrim($exception->getMessage(), '.')));
            } finally {
                $this->containers->evict($slug);
            }
        }
        $waiting = array_diff(array_keys($pending), array_keys($done), $failed);

        $stepsFailed = false;
        if ($done !== []) {
            $stepsFailed = !$this->step($this->publishAssets, new GivenCommandInput(), $output);
            $stepsFailed = !$this->checkHelpIndex($done, $output) || $stepsFailed;
        }
        foreach ($done as $slug => $plan) {
            try {
                $this->finish($plan, $version);
                $output->line(sprintf('%s: upgraded %s to %s; maintenance mode off.', $slug, $plan->recorded === null ? 'from an earlier version' : 'from ' . $plan->recorded, $version));
            } catch (Throwable $exception) {
                $failed[] = $slug;
                $output->error(sprintf('%s: the upgrade could not be recorded, so the site stays in maintenance mode: %s. Run upgrade again.', $slug, rtrim($exception->getMessage(), '.')));
            } finally {
                $this->containers->evict($slug);
            }
        }

        $finished = count($done) - count(array_intersect(array_keys($done), $failed));
        $output->line(sprintf('Upgraded %d %s to SightPress %s.', $finished, $finished === 1 ? 'site' : 'sites', $version));
        if ($failed !== []) {
            $output->error(sprintf('Failed, and in maintenance mode until upgrade finishes there: %s.', implode(', ', array_unique($failed))));
        }
        if ($waiting !== []) {
            $output->error(sprintf('Not upgraded yet because of --stop-on-error, and in maintenance mode until upgrade finishes there: %s.', implode(', ', $waiting)));
        }

        return $failed === [] && $waiting === [] && !$stepsFailed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Migrations and set-up, the search index when its format changed, and the page cache.
     */
    private function upgradeSite(Site $site, CommandOutput $output): void
    {
        $container = $this->containers->forSite($site);
        $versions = $this->migrator->migrate($site);
        $output->line(match (count($versions)) {
            0 => sprintf('%s: no migrations to run.', $site->slug),
            1 => sprintf('%s: ran 1 migration.', $site->slug),
            default => sprintf('%s: ran %d migrations.', $site->slug, count($versions)),
        });
        $migrated = new SiteMigrated($site, $container, $versions);
        $this->events->dispatch($migrated);
        foreach ($migrated->lines() as $line) {
            $output->line(sprintf('%s: %s', $site->slug, $line));
        }
        // What the migrations changed (modules, tables) is read again.
        $this->containers->evict($site->slug);
        $container = $this->containers->forSite($site);

        if (Services::get($container, ModuleRegistry::class)->has(SearchPage::MODULE) && !SearchIndex::isCurrentIn(new DbalSiteSettings(Services::get($container, Connection::class)))) {
            $counts = Services::get($container, SearchIndex::class)->reindex();
            $documents = array_sum($counts);
            $output->line(sprintf('%s: rebuilt the search index (%d %s).', $site->slug, $documents, $documents === 1 ? 'document' : 'documents'));
        }
        Services::get($container, SitePageCachePurger::class)->clearSite(null);
        $output->line(sprintf('%s: cleared the page cache.', $site->slug));
    }

    private function finish(SitePlan $plan, string $version): void
    {
        $container = $this->containers->forSite($plan->site);
        new UpgradeRecord(Services::get($container, Connection::class))->write($version, $plan->recorded, $this->installation->fingerprint(), $this->clock->now());
        Services::get($container, AuditTrail::class)->record(new AuditRecord(
            'site.upgraded',
            sprintf('Upgraded SightPress %s to %s.', $plan->recorded === null ? 'from an earlier version' : 'from ' . $plan->recorded, $version),
            null,
            'site',
            null,
            ['via' => 'cli', 'from' => $plan->recorded ?? '', 'to' => $version],
        ));
        $this->maintenance->off($plan->site);
    }

    /**
     * Runs another command as a step and shows what it wrote.
     *
     * @return bool whether it succeeded
     */
    private function step(Command $command, CommandInput $input, CommandOutput $output): bool
    {
        $collected = new CollectedOutput();
        $status = $command->run($input, $collected);
        foreach ($collected->lines as $line) {
            $output->line($line);
        }
        foreach ($collected->errors as $error) {
            $output->error($error);
        }

        return $status === self::SUCCESS;
    }

    /**
     * The help index ships with SightPress (A-5): when an upgraded site has the assistant on, it must be readable.
     *
     * @param array<string, SitePlan> $done
     */
    private function checkHelpIndex(array $done, CommandOutput $output): bool
    {
        if (!array_any($done, static fn (SitePlan $plan): bool => $plan->assistant)) {
            return true;
        }
        $sections = count($this->helpIndex->chunks());
        if ($sections === 0) {
            $output->error('The assistant\'s help index is missing or empty, so it can\'t answer questions about SightPress. Install SightPress again with Composer.');

            return false;
        }
        $output->line(sprintf('The assistant\'s help index has %d sections of the documentation.', $sections));

        return true;
    }

    /**
     * @return list<string>
     */
    private function systemCheckProblems(): array
    {
        $collected = new CollectedOutput();
        $status = $this->systemCheck->run(new GivenCommandInput(), $collected);

        return $status === self::SUCCESS ? [] : $collected->errors;
    }

    /**
     * The plan of each site to upgrade, read without writing anything; null (after saying why) when `--site` names
     * none.
     *
     * @return list<SitePlan>|null
     */
    private function plans(CommandInput $input, CommandOutput $output): ?array
    {
        $slug = trim((string) $input->option('site'));
        $sites = array_values(array_filter($this->sites->all(), static fn (Site $site): bool => $site->status !== SiteStatus::Deleted && ($slug === '' || $site->slug === $slug)));
        if ($slug !== '' && $sites === []) {
            $output->error(sprintf('There is no site "%s". See the sites with site:list.', $slug));

            return null;
        }

        return array_map($this->plan(...), $sites);
    }

    private function plan(Site $site): SitePlan
    {
        try {
            // Straight from the database: the site's read cache would make its table in a database not migrated yet.
            $connection = Services::get($this->containers->forSite($site), Connection::class);
            $modules = $this->modules->only($this->policy->onIds($this->policy->selection(new SiteModuleStore($connection)->choices())));
            // A database no migration ran on yet (a site added to the registry by hand) has nothing else to read.
            $record = $connection->createSchemaManager()->tablesExist([DbalSiteSettings::TABLE]) ? new UpgradeRecord($connection) : null;

            return new SitePlan(
                $site,
                $this->migrator->pendingVersions($site, $modules),
                $modules->has(SearchPage::MODULE) && ($record === null || !SearchIndex::isCurrentIn(new DbalSiteSettings($connection))),
                $modules->has(AssistantModule::ID),
                $record?->version(),
                $record?->fingerprint() !== $this->installation->fingerprint(),
                $record !== null && $this->maintenance->state($site) !== null,
            );
        } catch (Throwable $exception) {
            return new SitePlan($site, problem: $exception->getMessage());
        } finally {
            $this->containers->evict($site->slug);
        }
    }

    /**
     * @param list<SitePlan> $plans
     */
    private function describe(array $plans, int $from, int $to, string $version, CommandOutput $output): void
    {
        $output->line(sprintf('Dry run: nothing is changed. Upgrading to SightPress %s would do this.', $version));
        if ($from !== $to) {
            $output->line(sprintf('Site registry: upgrade from format version %d to %d. What each site needs is listed once that is done: run upgrade --dry-run again then.', $from, $to));
        }
        foreach ($plans as $plan) {
            $slug = $plan->site->slug;
            if ($plan->upToDate()) {
                $output->line(sprintf('%s: up to date, left alone.', $slug));
                continue;
            }
            if ($plan->problem !== null) {
                $output->line(sprintf('%s: its database can\'t be read, so upgrade will try and probably stop there: %s', $slug, $plan->problem));
                continue;
            }
            $steps = ['maintenance mode on'];
            $count = count($plan->migrations);
            $steps[] = match ($count) {
                0 => 'no migrations',
                1 => '1 migration (' . $plan->migrations[0] . ')',
                default => sprintf('%d migrations (%s)', $count, implode(', ', $plan->migrations)),
            };
            if ($plan->reindex) {
                $steps[] = 'rebuild the search index';
            }
            $steps[] = 'clear the page cache';
            $steps[] = sprintf('record the upgrade %s to %s', $plan->recorded === null ? 'from an earlier version' : 'from ' . $plan->recorded, $version);
            $steps[] = 'maintenance mode off';
            $output->line(sprintf('%s: %s.', $slug, implode('; ', $steps)));
        }
        $output->line('Once for all sites: empty the cache folder, publish the themes\' files' . (array_any($plans, static fn (SitePlan $plan): bool => $plan->assistant && !$plan->upToDate()) ? ', check the assistant\'s help index.' : '.'));
        $output->line('Before the real run, back up every site\'s database and files, the .env file and the config folder.');
    }
}
