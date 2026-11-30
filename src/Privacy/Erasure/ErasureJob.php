<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\Contract\ScheduleDue;

/**
 * The privacy module's job in `schedule:run` for *Delete your account* (GD-4).
 */
final readonly class ErasureJob
{
    public function __invoke(ScheduleDue $event): void
    {
        $counts = Services::get($event->services, Erasures::class)->runDue($event->now);
        if (array_sum($counts) > 0) {
            $event->report(sprintf('Deleted accounts: %d erased, %d failed, %d cancelled.', $counts['erased'], $counts['failed'], $counts['cancelled']));
        }
    }
}
