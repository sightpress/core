<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Format;

use DateTimeInterface;
use DateTimeZone;
use SightPress\Core\Http\CurrentRequest;
use SightPress\Core\Template\DateFormatter;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Locale\FormatStyle;
use SightPress\Module\Locale\LocaleFormats;
use SightPress\Module\Locale\NameWidth;

/**
 * The site's {@see LocaleFormats} for modules (module-interface 0.6, ADR-0080): while a page, screen or email is
 * being rendered, the format locale and time zone of whoever it is for ({@see \SightPress\Core\Template\FormatLocale});
 * outside one (a job, a command), the site's default locale and time zone. {@see withLocale()} gives another
 * person's, for example an email's recipient's.
 */
final readonly class SiteLocaleFormats implements LocaleFormats
{
    public function __construct(
        private Site $site,
        private CurrentRequest $request,
        private DateFormatter $dates,
    ) {
    }

    public function locale(): string
    {
        return $this->current()->locale();
    }

    public function timeZone(): DateTimeZone
    {
        return $this->current()->timeZone();
    }

    public function withLocale(string $locale): LocaleFormats
    {
        return $this->current()->withLocale($locale);
    }

    public function date(DateTimeInterface $value, FormatStyle $style = FormatStyle::Long): string
    {
        return $this->current()->date($value, $style);
    }

    public function time(DateTimeInterface $value, FormatStyle $style = FormatStyle::Short): string
    {
        return $this->current()->time($value, $style);
    }

    public function dateTime(DateTimeInterface $value, FormatStyle $dateStyle = FormatStyle::Medium, FormatStyle $timeStyle = FormatStyle::Short): string
    {
        return $this->current()->dateTime($value, $dateStyle, $timeStyle);
    }

    public function monthName(int $month, NameWidth $width = NameWidth::Wide, bool $standAlone = true): string
    {
        return $this->current()->monthName($month, $width, $standAlone);
    }

    public function weekdayName(int $isoDay, NameWidth $width = NameWidth::Wide, bool $standAlone = true): string
    {
        return $this->current()->weekdayName($isoDay, $width, $standAlone);
    }

    public function firstDayOfWeek(): int
    {
        return $this->current()->firstDayOfWeek();
    }

    public function number(int|float $value, ?int $fractionDigits = null): string
    {
        return $this->current()->number($value, $fractionDigits);
    }

    public function percent(float $ratio, int $fractionDigits = 0): string
    {
        return $this->current()->percent($ratio, $fractionDigits);
    }

    public function fileSize(int $bytes): string
    {
        return $this->current()->fileSize($bytes);
    }

    private function current(): IntlLocaleFormats
    {
        $default = Viewer::forPage($this->site->defaultLocale, $this->site->defaultTimezone);
        $request = $this->request->find();

        return $this->dates->formats($request === null ? $default : Viewer::fromRequest($request, $default));
    }
}
