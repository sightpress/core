<?php

declare(strict_types=1);

namespace SightPress\Core\Analytics\Chart;

use DateTimeImmutable;
use DateTimeZone;
use SightPress\Core\Template\Format\IntlLocaleFormats;

/**
 * Numbers and days written the way a locale writes them: `1,349` / `1 349`, `12%` / `12 %`, "Tuesday 4 November" /
 * "terça-feira, 4 de novembro". Days are `Y-m-d` already in the site's time zone, so they are never shifted.
 */
final readonly class ChartFormat
{
    private IntlLocaleFormats $formats;

    public function __construct(public string $locale)
    {
        $this->formats = new IntlLocaleFormats($locale, 'UTC');
    }

    public function number(int|float $value): string
    {
        return $this->formats->number(is_float($value) ? round($value, 2) : $value);
    }

    /**
     * A change in per cent, without its sign (the sentence says up or down): 12.5 → "12.5%".
     */
    public function percent(float $change): string
    {
        return $this->formats->percent(abs($change) / 100, 1);
    }

    /**
     * A day in full, with the weekday: "Tuesday 4 November".
     */
    public function day(string $day): string
    {
        return $this->format($day, 'EEEEdMMMM');
    }

    /**
     * A day for an axis: "4 Nov".
     */
    public function shortDay(string $day): string
    {
        return $this->format($day, 'dMMM');
    }

    /**
     * A day with its year, for ranges: "4 November 2026".
     */
    public function longDay(string $day): string
    {
        return $this->format($day, 'dMMMMy');
    }

    private function format(string $day, string $skeleton): string
    {
        return $this->formats->skeleton(new DateTimeImmutable($day, new DateTimeZone('UTC')), $skeleton);
    }
}
