<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Export;

use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\Contract\ScheduleDue;

/**
 * The privacy module's job in `schedule:run` for *Download your data* (GD-3): builds what was asked for and deletes
 * downloads older than 7 days.
 */
final readonly class ExportJob
{
    public function __invoke(ScheduleDue $event): void
    {
        $counts = Services::get($event->services, DataExports::class)->runDue($event->now);
        if ($counts['built'] + $counts['failed'] + $counts['deleted'] > 0) {
            $event->report(sprintf('Downloads of data: %d prepared, %d failed, %d deleted after 7 days.', $counts['built'], $counts['failed'], $counts['deleted']));
        }
    }
}
