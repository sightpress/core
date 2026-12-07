<?php

declare(strict_types=1);

namespace SightPress\Core\Cache\Command;

use SightPress\Core\Cache\PageCacheClearing;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\SiteStatus;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;

/**
 * `site:cache:clear <slug>`: drops a site's page cache and read cache on every app server that shares the store, as
 * the *Clear the page cache* button on *Settings → Performance* does. Recorded in the audit log, by the command line.
 * Pages normally update by themselves the moment they change; this is for a change made outside SightPress.
 */
final readonly class ClearPageCacheCommand implements Command
{
    public function __construct(
        private SiteRepository $sites,
        private SiteContainerFactory $containers,
    ) {
    }

    public function name(): string
    {
        return 'site:cache:clear';
    }

    public function description(): string
    {
        return 'Clears a site\'s page cache on every server, so every page is made again on its next visit.';
    }

    public function parameters(): array
    {
        return [new CommandParameter('slug', 'Slug of the site:', required: true)];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $slug = trim((string) $input->argument('slug'));
        $site = $this->sites->find($slug);
        if ($site === null || $site->status === SiteStatus::Deleted) {
            $output->error(sprintf('There is no site "%s". See the sites with site:list.', $slug));

            return self::FAILURE;
        }
        Services::get($this->containers->forSite($site), PageCacheClearing::class)->clear(null);
        $output->line(sprintf('Cleared the page cache of %s. Each page is made again the next time someone visits it.', $site->name));

        return self::SUCCESS;
    }
}
