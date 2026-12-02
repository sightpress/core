<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use DateTimeInterface;
use InvalidArgumentException;
use SightPress\Core\Template\Format\IntlLocaleFormats;
use SightPress\Module\Locale\FormatStyle;

/**
 * Dates and numbers for whoever is looking, in their format locale ({@see FormatLocale}) and time zone: "14 Nov
 * 2026, 17:05:00" in en-GB. Dates are stored in UTC and converted only here. An unknown locale falls back to ICU's
 * root formats; an unknown time zone is an error.
 */
final readonly class DateFormatter
{
    private FormatLocale $locales;

    public function __construct(?FormatLocale $locales = null)
    {
        $this->locales = $locales ?? new FormatLocale();
    }

    /**
     * Every format for a viewer, already in their format locale and time zone.
     */
    public function formats(Viewer $viewer): IntlLocaleFormats
    {
        return new IntlLocaleFormats($this->locales->of($viewer), $viewer->timezone);
    }

    /**
     * @param string $style short, medium, long or full, for both the date and the time
     */
    public function dateTime(?DateTimeInterface $value, Viewer $viewer, string $style = 'medium'): string
    {
        return $value === null ? '' : $this->formats($viewer)->dateTime($value, self::style($style), self::style($style));
    }

    /**
     * @param string $style short, medium, long or full
     */
    public function date(?DateTimeInterface $value, Viewer $viewer, string $style = 'long'): string
    {
        return $value === null ? '' : $this->formats($viewer)->date($value, self::style($style));
    }

    /**
     * @param string $style short, medium, long or full
     */
    public function time(?DateTimeInterface $value, Viewer $viewer, string $style = 'short'): string
    {
        return $value === null ? '' : $this->formats($viewer)->time($value, self::style($style));
    }

    /**
     * @throws InvalidArgumentException for any other style
     */
    public static function style(string $style): FormatStyle
    {
        return FormatStyle::tryFrom($style) ?? throw new InvalidArgumentException(sprintf(
            'Date style "%s" is not valid: use short, medium, long or full.',
            $style,
        ));
    }
}
