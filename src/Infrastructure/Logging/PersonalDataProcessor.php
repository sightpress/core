<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Masks personal data in every log record before it is written ({@see PersonalDataScrubber}): the message, the
 * context (exceptions too) and the extra values, on every channel and at every level (H-1.8, ADR-0103).
 */
final readonly class PersonalDataProcessor implements ProcessorInterface
{
    public function __construct(private PersonalDataScrubber $scrubber)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->scrubber->scrub($record->message),
            context: $this->scrubber->scrubArray($record->context),
            extra: $this->scrubber->scrubArray($record->extra),
        );
    }
}
