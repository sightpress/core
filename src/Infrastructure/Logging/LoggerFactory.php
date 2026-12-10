<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Logging;

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use SightPress\Core\Tenant\TenantConfig;

/**
 * Builds the tenant's logger: one channel per area (`app`, `sites`, `security` …), all written to the log file or
 * stream from the tenant config (`log.path`, for example `php://stderr` in containers), with timestamps in UTC.
 *
 * Never log secrets: passwords, keys, tokens or database credentials. Personal data is masked in every record of every
 * channel ({@see PersonalDataProcessor}, H-1.8): the message's values are filled in first, then everything is masked.
 */
final readonly class LoggerFactory
{
    public function __construct(private TenantConfig $config, private PersonalDataScrubber $scrubber = new PersonalDataScrubber())
    {
    }

    public function create(string $channel = 'app'): Logger
    {
        $logger = new Logger($channel);
        $logger->setTimezone(new \DateTimeZone('UTC'));
        $logger->pushHandler(new StreamHandler($this->config->logPath, $this->config->logLevel));
        // The last processor pushed runs first: the values are masked before they are filled into the message.
        $logger->pushProcessor(new PsrLogMessageProcessor(removeUsedContextFields: true));
        $logger->pushProcessor(new PersonalDataProcessor($this->scrubber));

        return $logger;
    }
}
