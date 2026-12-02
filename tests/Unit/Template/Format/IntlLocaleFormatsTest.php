<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Format;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\Format\IntlLocaleFormats;
use SightPress\Module\Locale\FormatStyle;
use SightPress\Module\Locale\NameWidth;

#[CoversClass(IntlLocaleFormats::class)]
final class IntlLocaleFormatsTest extends TestCase
{
    /**
     * Long date, short date + time, month (stand-alone, then abbreviated in a sentence), weekday, first day of the
     * week (ISO), number, percent: 27 November 2026, 14:05 UTC, shown in London (UTC+0 in November).
     *
     * @return array<string, array{string, string, string, string, string, int, string, string}>
     */
    public static function locales(): array
    {
        // Swiss German's thousands separator changed between ICU versions (’ or ').
        $swiss = self::swiss();

        return [
            'en-GB' => ["27 November 2026", "27/11/2026, 14:05", "November", "Nov", "Friday", 1, "1,234,567.5", "12.5%"],
            'en-US' => ["November 27, 2026", "11/27/26, 2:05\u{202F}PM", "November", "Nov", "Friday", 7, "1,234,567.5", "12.5%"],
            'pt-PT' => ["27 de novembro de 2026", "27/11/26, 14:05", "novembro", "nov.", "sexta-feira", 7, "1\u{00A0}234\u{00A0}567,5", "12,5%"],
            'pt-BR' => ["27 de novembro de 2026", "27/11/2026, 14:05", "novembro", "nov.", "sexta-feira", 7, "1.234.567,5", "12,5%"],
            'es-ES' => ["27 de noviembre de 2026", "27/11/26, 14:05", "noviembre", "nov", "viernes", 1, "1.234.567,5", "12,5\u{00A0}%"],
            'es-MX' => ["27 de noviembre de 2026", "27/11/26, 2:05\u{202F}p.m.", "noviembre", "nov", "viernes", 7, "1,234,567.5", "12.5%"],
            'fr-FR' => ["27 novembre 2026", "27/11/2026 14:05", "novembre", "nov.", "vendredi", 1, "1\u{202F}234\u{202F}567,5", "12,5\u{00A0}%"],
            'fr-CA' => ["27 novembre 2026", "2026-11-27 14 h 05", "novembre", "nov.", "vendredi", 7, "1\u{00A0}234\u{00A0}567,5", "12,5\u{00A0}%"],
            'de-DE' => ["27. November 2026", "27.11.26, 14:05", "November", "Nov.", "Freitag", 1, "1.234.567,5", "12,5\u{00A0}%"],
            'de-CH' => ["27. November 2026", "27.11.26, 14:05", "November", "Nov.", "Freitag", 1, "1{$swiss}234{$swiss}567.5", "12.5%"],
            'it-IT' => ["27 novembre 2026", "27/11/26, 14:05", "novembre", "nov", "venerdì", 1, "1.234.567,5", "12,5%"],
        ];
    }

    #[DataProvider('locales')]
    public function testEachLocaleWritesDatesAndNumbersItsOwnWay(string $date, string $dateTime, string $month, string $shortMonth, string $weekday, int $firstDay, string $number, string $percent): void
    {
        $locale = (string) $this->dataName();
        $formats = new IntlLocaleFormats($locale, 'Europe/London');
        $at = new DateTimeImmutable('2026-11-27 14:05:00', new DateTimeZone('UTC'));

        self::assertSame($locale, $formats->locale());
        self::assertSame([$date, $dateTime, $month, $shortMonth, $weekday, $firstDay, $number, $percent], [
            $formats->date($at),
            $formats->dateTime($at, FormatStyle::Short, FormatStyle::Short),
            $formats->monthName(11),
            $formats->monthName(11, NameWidth::Abbreviated, false),
            $formats->weekdayName(5),
            $formats->firstDayOfWeek(),
            $formats->number(1234567.5),
            $formats->percent(0.125, 1),
        ]);
    }

    public function testDatesAreShownInTheTimeZoneGiven(): void
    {
        $formats = new IntlLocaleFormats('en-GB', 'Asia/Tokyo');
        $at = new DateTimeImmutable('2026-11-27 20:30:00', new DateTimeZone('UTC'));

        self::assertSame('Asia/Tokyo', $formats->timeZone()->getName());
        self::assertSame('28 November 2026', $formats->date($at));
        self::assertSame('05:30', $formats->time($at));
        self::assertSame('28 Nov 2026, 05:30', $formats->dateTime($at));
        self::assertSame('Saturday 28 November', $formats->skeleton($at, 'EEEEdMMMM'));
    }

    public function testCalendarNamesComeInEveryWidthAndForm(): void
    {
        $formats = new IntlLocaleFormats('en-GB', 'UTC');

        self::assertSame(['January', 'Jan', 'J', 'Monday', 'Mon', 'M', 'Sunday'], [
            $formats->monthName(1),
            $formats->monthName(1, NameWidth::Abbreviated),
            $formats->monthName(1, NameWidth::Narrow),
            $formats->weekdayName(1),
            $formats->weekdayName(1, NameWidth::Abbreviated),
            $formats->weekdayName(1, NameWidth::Narrow),
            $formats->weekdayName(7),
        ]);
        // Slavic languages name a month differently on its own and inside a date.
        $polish = new IntlLocaleFormats('pl-PL', 'UTC');
        self::assertSame(['listopad', 'listopada'], [$polish->monthName(11), $polish->monthName(11, NameWidth::Wide, false)]);
    }

    public function testNumbersTakeTheDecimalsAskedFor(): void
    {
        $formats = new IntlLocaleFormats('de-CH', 'UTC');

        $swiss = self::swiss();
        self::assertSame(["1{$swiss}235", "1{$swiss}234.50", '0.333333', '25%', '2.5 MB', '840 KB', '12 B', '10 GB'], [
            $formats->number(1234.6, 0),
            $formats->number(1234.5, 2),
            $formats->number(1 / 3),
            $formats->percent(0.25),
            $formats->fileSize(2_621_440),
            $formats->fileSize(860_160),
            $formats->fileSize(12),
            $formats->fileSize(10 * 1024 ** 3),
        ]);
    }

    public function testACalendarIsUsedOnlyWhenTheLocaleNamesIt(): void
    {
        $at = new DateTimeImmutable('2026-11-27 12:00:00', new DateTimeZone('UTC'));

        self::assertSame('27 November 2026', new IntlLocaleFormats('en-GB', 'UTC')->date($at));
        self::assertStringContainsString('Kislev', new IntlLocaleFormats('en-GB-u-ca-hebrew', 'UTC')->date($at));
        self::assertStringContainsString('令和', new IntlLocaleFormats('ja-JP-u-ca-japanese', 'UTC')->date($at));
        // Month names still count Gregorian months.
        self::assertSame('November', new IntlLocaleFormats('en-GB-u-ca-hebrew', 'UTC')->monthName(11));
    }

    public function testAnotherLocaleKeepsTheTimeZoneAndNoLocaleIsTheSourceOne(): void
    {
        $formats = new IntlLocaleFormats('', 'Europe/Lisbon')->withLocale('pt-PT');

        self::assertSame('pt-PT', $formats->locale());
        self::assertSame('Europe/Lisbon', $formats->timeZone()->getName());
        self::assertSame('en-GB', new IntlLocaleFormats('', 'UTC')->locale());
    }

    /**
     * The thousands separator of de-CH in the ICU version the tests run with.
     */
    public static function swiss(): string
    {
        return (string) new \NumberFormatter('de-CH', \NumberFormatter::DECIMAL)->getSymbol(\NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
    }
}
