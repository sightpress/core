<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Contract;

use Psr\Container\ContainerInterface;
use SightPress\Core\Tenant\Site;

/**
 * Dispatched by `site:migrate` for each site once its migrations ran, even when none were missing: a module that
 * sets something up on a new site ({@see SiteProvisioning}) brings it in line with the installed version here, so an
 * existing site gets what a new release adds, such as a new permission. Listeners
 * (`subscribers()->listen(SiteMigrated::class, …)`) must be safe to run again and add only what is missing: never
 * undo an admin's changes.
 *
 * A listener takes the services it needs from {@see self::$services} (the site's container, against its own
 * database) and tells the operator what it did with {@see report()}. If a listener throws, the site is reported as
 * failed and the others go on.
 */
final class SiteMigrated
{
    /** @var list<string> */
    private array $lines = [];

    /**
     * @param list<string> $versions the migrations that ran, oldest first; none when the database was up to date
     */
    public function __construct(
        public readonly Site $site,
        public readonly ContainerInterface $services,
        public readonly array $versions = [],
    ) {
    }

    /**
     * A sentence for the operator about what was brought up to date.
     */
    public function report(string $line): void
    {
        $this->lines[] = $line;
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->lines;
    }
}
