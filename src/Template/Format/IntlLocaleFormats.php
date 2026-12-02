<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Format;

use DateTimeInterface;
use DateTimeZone;
use IntlCalendar;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use NumberFormatter;
use SightPress\Module\Locale\FormatStyle;
use SightPress\Module\Locale\LocaleFormats;
use SightPress\Module\Locale\NameWidth;

/**
 * Dates, times, calendar names and numbers in one locale and time zone, with `intl` (D54). The locale is already the
 * format locale ({@see \SightPress\Core\Template\FormatLocale}); this class never chooses it.
 *
 * The calendar is Gregorian unless the locale asks for another one with a `-u-ca-` keyword (`he-IL-u-ca-hebrew`).
 * Month and weekday names always count Gregorian months and ISO weekdays. Every formatter is built once per locale,
 * time zone and pattern, and kept for the rest of the process: they don't change.
 */
final class IntlLocaleFormats implements LocaleFormats
{
    private const array STYLES = [
        'full' => IntlDateFormatter::FULL,
        'long' => IntlDateFormatter::LONG,
        'medium' => IntlDateFormatter::MEDIUM,
        'short' => IntlDateFormatter::SHORT,
    ];

    /** Stand-alone (`L`, `c`) and in-sentence (`M`, `E`) patterns for each width. */
    private const array MONTHS = ['wide' => ['LLLL', 'MMMM'], 'abbreviated' => ['LLL', 'MMM'], 'narrow' => ['LLLLL', 'MMMMM']];

    private const array WEEKDAYS = ['wide' => ['cccc', 'EEEE'], 'abbreviated' => ['ccc', 'EEE'], 'narrow' => ['ccccc', 'EEEEE']];

    /** 1 January 2024 was a Monday, so day N of that week is ISO weekday N. */
    private const string MONDAY = '2024-01-01';

    /** @var array<string, IntlDateFormatter> */
    private static array $dates = [];

    /** @var array<string, NumberFormatter> */
    private static array $numbers = [];

    /** @var non-empty-string */
    private readonly string $locale;

    /**
     * @param string $locale   BCP 47 (`de-CH`, `pt`, `he-IL-u-ca-hebrew`); an empty one is the source locale, en-GB
     * @param string $timeZone IANA time zone; an unknown one is an error when the first date is formatted
     */
    public function __construct(string $locale, private readonly string $timeZone)
    {
        $this->locale = $locale === '' ? 'en-GB' : $locale;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function timeZone(): DateTimeZone
    {
        return new DateTimeZone($this->timeZone);
    }

    public function withLocale(string $locale): LocaleFormats
    {
        return new self($locale, $this->timeZone);
    }

    public function date(DateTimeInterface $value, FormatStyle $style = FormatStyle::Long): string
    {
        return $this->styled($value, self::STYLES[$style->value], IntlDateFormatter::NONE);
    }

    public function time(DateTimeInterface $value, FormatStyle $style = FormatStyle::Short): string
    {
        return $this->styled($value, IntlDateFormatter::NONE, self::STYLES[$style->value]);
    }

    public function dateTime(DateTimeInterface $value, FormatStyle $dateStyle = FormatStyle::Medium, FormatStyle $timeStyle = FormatStyle::Short): string
    {
        return $this->styled($value, self::STYLES[$dateStyle->value], self::STYLES[$timeStyle->value]);
    }

    public function monthName(int $month, NameWidth $width = NameWidth::Wide, bool $standAlone = true): string
    {
        $day = new \DateTimeImmutable(sprintf('2024-%02d-15', $month), new DateTimeZone('UTC'));

        return $this->pattern($day, self::MONTHS[$width->value][$standAlone ? 0 : 1]);
    }

    public function weekdayName(int $isoDay, NameWidth $width = NameWidth::Wide, bool $standAlone = true): string
    {
        $day = new \DateTimeImmutable(self::MONDAY, new DateTimeZone('UTC'))->modify('+' . ($isoDay - 1) . ' days');

        return $this->pattern($day, self::WEEKDAYS[$width->value][$standAlone ? 0 : 1]);
    }

    public function firstDayOfWeek(): int
    {
        $calendar = IntlCalendar::createInstance(null, $this->locale);
        // ICU counts from Sunday (1) to Saturday (7); ISO from Monday (1) to Sunday (7).
        $day = $calendar instanceof IntlCalendar ? $calendar->getFirstDayOfWeek() : IntlCalendar::DOW_MONDAY;

        return $day === IntlCalendar::DOW_SUNDAY ? 7 : max(1, min(6, (int) $day - 1));
    }

    public function number(int|float $value, ?int $fractionDigits = null): string
    {
        $key = $fractionDigits === null ? 'decimal' : 'decimal.' . $fractionDigits;
        $formatter = self::$numbers[$this->locale . '|' . $key] ??= self::numberFormatter($this->locale, NumberFormatter::DECIMAL, $fractionDigits, $fractionDigits ?? 6);

        return (string) $formatter->format($value);
    }

    public function percent(float $ratio, int $fractionDigits = 0): string
    {
        $formatter = self::$numbers[$this->locale . '|percent.' . $fractionDigits] ??= self::numberFormatter($this->locale, NumberFormatter::PERCENT, 0, $fractionDigits);

        return (string) $formatter->format($ratio);
    }

    /**
     * Bytes, then KB, MB and GB of 1,024 each, with one decimal under 10: "840 KB", "2.5 MB", "2,5 MB".
     */
    public function fileSize(int $bytes): string
    {
        [$value, $unit] = [(float) max(0, $bytes), 'B'];
        foreach (['KB', 'MB', 'GB'] as $next) {
            if ($value < 1024) {
                break;
            }
            $value /= 1024;
            $unit = $next;
        }
        $digits = $unit !== 'B' && $value < 10 ? 1 : 0;
        $formatter = self::$numbers[$this->locale . '|size.' . $digits] ??= self::numberFormatter($this->locale, NumberFormatter::DECIMAL, 0, $digits);

        return $formatter->format($value) . ' ' . $unit;
    }

    /**
     * A day in a locale's own order for a pattern skeleton (`EEEEdMMMM` gives "Tuesday 4 November" in en-GB and
     * "terça-feira, 4 de novembro" in pt-PT), in this time zone.
     */
    public function skeleton(DateTimeInterface $value, string $skeleton): string
    {
        $formatter = self::$dates[$this->locale . '|' . $this->timeZone . '|skeleton.' . $skeleton] ??= new IntlDateFormatter(
            $this->locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $this->timeZone,
            $this->calendar(),
            (string) new IntlDatePatternGenerator($this->locale)->getBestPattern($skeleton),
        );

        return (string) $formatter->format($value);
    }

    private function styled(DateTimeInterface $value, int $dateType, int $timeType): string
    {
        $formatter = self::$dates[$this->locale . '|' . $this->timeZone . '|' . $dateType . '.' . $timeType] ??= new IntlDateFormatter(
            $this->locale,
            $dateType,
            $timeType,
            $this->timeZone,
            $this->calendar(),
        );

        return (string) $formatter->format($value);
    }

    private function pattern(DateTimeInterface $value, string $pattern): string
    {
        $formatter = self::$dates[$this->locale . '|UTC|' . $pattern] ??= new IntlDateFormatter(
            $this->locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            'UTC',
            IntlDateFormatter::GREGORIAN,
            $pattern,
        );

        return (string) $formatter->format($value);
    }

    /**
     * Gregorian, unless the locale names its calendar (gap 15): scheduling and retention maths never use this.
     */
    private function calendar(): int
    {
        return str_contains(strtolower($this->locale), '-u-ca-') ? IntlDateFormatter::TRADITIONAL : IntlDateFormatter::GREGORIAN;
    }

    private static function numberFormatter(string $locale, int $style, ?int $minDigits, int $maxDigits): NumberFormatter
    {
        $formatter = new NumberFormatter($locale, $style);
        if ($minDigits !== null) {
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $minDigits);
        }
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $maxDigits);

        return $formatter;
    }
}
