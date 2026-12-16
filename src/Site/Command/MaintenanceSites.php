<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Command;

use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\SiteStatus;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;

/**
 * The sites `maintenance:on` and `maintenance:off` act on: the one `--site` names, or every site that isn't deleted.
 */
final readonly class MaintenanceSites
{
    public function __construct(private SiteRepository $sites)
    {
    }

    /**
     * @return list<Site>|null null (after saying why) when `--site` names no site
     */
    public function chosen(CommandInput $input, CommandOutput $output): ?array
    {
        $slug = trim((string) $input->option('site'));
        $sites = array_values(array_filter($this->sites->all(), static fn (Site $site): bool => $site->status !== SiteStatus::Deleted && ($slug === '' || $site->slug === $slug)));
        if ($slug !== '' && $sites === []) {
            $output->error(sprintf('There is no site "%s". See the sites with site:list.', $slug));

            return null;
        }

        return $sites;
    }
}
