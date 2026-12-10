<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Modules;

use Psr\Log\LoggerInterface;
use RuntimeException;
use SightPress\Module\Schedule\ScheduledJob;
use SightPress\Module\Schedule\ScheduleRun;

/**
 * A scheduled job that fails for a person (H-1.8): it logs their name as a known field, then fails with an exception
 * holding their email address, phone number and IP address.
 */
final readonly class CanaryJob implements ScheduledJob
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function run(ScheduleRun $run): void
    {
        $this->logger->warning('Texting {first_name} {last_name} failed.', ['first_name' => CanaryModule::FIRST_NAME, 'last_name' => CanaryModule::LAST_NAME]);

        throw new RuntimeException(sprintf('Could not text <%s> on %s from %s.', CanaryModule::EMAIL, CanaryModule::PHONE, CanaryModule::IP));
    }
}
