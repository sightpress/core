<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Contract;

use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Privacy\Erasure\ErasureLog;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\SiteStatus;
use Throwable;

/**
 * Sites whose list of erased accounts was made with a key that isn't in use any more (stage-5 gap 7), for `system:check`.
 */
final readonly class ErasureKeyReport
{
    public function __construct(
        private SiteRepository $sites,
        private SiteContainerFactory $containers,
    ) {
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];
        foreach ($this->sites->all() as $site) {
            try {
                $unknown = $site->status === SiteStatus::Deleted ? 0 : Services::get($this->containers->forSite($site), ErasureLog::class)->withUnknownKey();
            } catch (Throwable) {
                // A database that isn't ready, or no APP_SECRET: other checks say so.
                continue;
            }
            if ($unknown > 0) {
                $notes[] = sprintf('Site "%s" has %d deleted account(s) recorded with another key. If a backup is restored, site:privacy:reapply-erasures can\'t recognise them: set PRIVACY_ERASURE_KEY to the key used then (the old APP_SECRET if none was set).', $site->slug, $unknown);
            }
        }

        return $notes;
    }
}
