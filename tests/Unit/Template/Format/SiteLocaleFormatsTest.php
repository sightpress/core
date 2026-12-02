<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Format;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\CurrentRequest;
use SightPress\Core\Template\DateFormatter;
use SightPress\Core\Template\Format\SiteLocaleFormats;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Module\Locale\FormatStyle;
use SightPress\Module\Locale\NameWidth;

#[CoversClass(SiteLocaleFormats::class)]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Http')]
#[UsesNamespace('SightPress\Core\Infrastructure\Crypto')]
final class SiteLocaleFormatsTest extends TestCase
{
    public function testOutsideARequestTheSitesDefaultsAreUsed(): void
    {
        $formats = new SiteLocaleFormats(PageFixture::site(['pt-PT', 'en-GB']), new CurrentRequest(), new DateFormatter());
        $at = new DateTimeImmutable('2026-11-27 14:05:00', new DateTimeZone('UTC'));

        self::assertSame('pt-PT', $formats->locale());
        self::assertSame('Europe/London', $formats->timeZone()->getName());
        self::assertSame([
            '27 de novembro de 2026', '14:05', '27/11/26, 14:05', 'novembro', 'sexta', 7, "1\u{00A0}234,5", '25%', '2,5 MB',
        ], [
            $formats->date($at),
            $formats->time($at),
            $formats->dateTime($at, FormatStyle::Short),
            $formats->monthName(11),
            $formats->weekdayName(5, NameWidth::Abbreviated),
            $formats->firstDayOfWeek(),
            $formats->number(1234.5),
            $formats->percent(0.25),
            $formats->fileSize(2_621_440),
        ]);
        self::assertSame('en-US', $formats->withLocale('en-US')->locale());
    }

    public function testWhileSomethingIsRenderedItFollowsWhoItIsFor(): void
    {
        $current = new CurrentRequest();
        $formats = new SiteLocaleFormats(PageFixture::site(['en-GB', 'de-CH']), $current, new DateFormatter());
        $current->swap(new ServerRequest('GET', '/de-ch/')->withAttribute(Viewer::class, Viewer::forPage('de-CH', 'Europe/Zurich')));

        self::assertSame('de-CH', $formats->locale());
        self::assertSame('Europe/Zurich', $formats->timeZone()->getName());
        self::assertSame('1' . IntlLocaleFormatsTest::swiss() . '234.5', $formats->number(1234.5));
    }
}
