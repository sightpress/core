<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Upgrade;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use SightPress\Core\Site\DbalSiteSettings;

/**
 * What `upgrade` wrote in a site's database the last time it finished there (H-4.1): the version it upgraded to and
 * from, when, and the fingerprint of what was installed ({@see Installation::fingerprint()}), so the next run knows
 * whether anything changed. Read and written straight from the database, never through the read cache.
 */
final readonly class UpgradeRecord
{
    public const string VERSION = 'upgrade.version';

    public const string FROM = 'upgrade.from';

    public const string AT = 'upgrade.at';

    public const string FINGERPRINT = 'upgrade.fingerprint';

    private DbalSiteSettings $settings;

    public function __construct(Connection $connection)
    {
        $this->settings = new DbalSiteSettings($connection);
    }

    /**
     * The version of the last upgrade, or null when the site never had one (it was made before 0.8, or by this
     * version's `site:create`).
     */
    public function version(): ?string
    {
        return $this->settings->get(self::VERSION);
    }

    public function fingerprint(): ?string
    {
        return $this->settings->get(self::FINGERPRINT);
    }

    public function write(string $version, ?string $from, string $fingerprint, DateTimeImmutable $at): void
    {
        $this->settings->set(self::VERSION, $version);
        $this->settings->set(self::FROM, $from ?? '');
        $this->settings->set(self::AT, $at->format(DateTimeInterface::ATOM));
        $this->settings->set(self::FINGERPRINT, $fingerprint);
    }
}
