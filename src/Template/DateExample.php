<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use DateTimeImmutable;
use DateTimeZone;
use Stringable;
use SightPress\Core\Template\Format\IntlLocaleFormats;

/**
 * An example of a date (and time) the way the reader's format locale writes it, for the hints next to date and
 * time fields (D54): "27/11/2026" in en-GB, "11/27/2026" in en-US, "27.11.2026 14:30" in de-CH. The field's value
 * itself stays ISO 8601; browsers show their own date pickers. Put it in a {@see Message} as a parameter.
 */
final readonly class DateExample implements Stringable
{
    /** A day after the 12th, so the order of day and month is clear. */
    private const string DAY = '2026-11-27 14:30:00';

    public function __construct(public bool $withTime = false)
    {
    }

    public function in(string $locale): string
    {
        return new IntlLocaleFormats($locale, 'UTC')->skeleton(new DateTimeImmutable(self::DAY, new DateTimeZone('UTC')), $this->withTime ? 'yyyyMMddjmm' : 'yyyyMMdd');
    }

    /**
     * The example in en-GB, for logs and the command line.
     */
    public function __toString(): string
    {
        return $this->in('en-GB');
    }
}
