<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Upgrade;

use SightPress\Core\Tenant\Site;

/**
 * What `upgrade` has to do for one site (H-4.1), worked out without changing anything.
 */
final readonly class SitePlan
{
    /**
     * @param list<string> $migrations       versions the site's database doesn't have yet, oldest first
     * @param bool         $reindex          the search index must be built again: its format changed, or is unknown
     * @param bool         $assistant        the AI assistant is on for the site
     * @param string|null  $recorded         the version of the last upgrade, if there was one
     * @param bool         $changed          something was installed or updated since the last upgrade
     * @param bool         $inMaintenance    the site is in maintenance (an earlier upgrade didn't finish)
     * @param string|null  $problem          why the plan couldn't be worked out (the site's database can't be read)
     */
    public function __construct(
        public Site $site,
        public array $migrations = [],
        public bool $reindex = false,
        public bool $assistant = false,
        public ?string $recorded = null,
        public bool $changed = true,
        public bool $inMaintenance = false,
        public ?string $problem = null,
    ) {
    }

    public function upToDate(): bool
    {
        return $this->problem === null && $this->migrations === [] && !$this->reindex && !$this->changed && !$this->inMaintenance;
    }
}
