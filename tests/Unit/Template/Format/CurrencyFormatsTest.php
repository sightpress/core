<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\Format\CurrencyFormats;
use SightPress\Module\Money\Money;

#[CoversClass(CurrencyFormats::class)]
final class CurrencyFormatsTest extends TestCase
{
    /**
     * @return array<string, array{int, string, string}>
     */
    public static function amounts(): array
    {
        return [
            'GBP' => [1250, 'GBP', '£12.50'],
            'EUR' => [1250, 'EUR', "12,50\u{00A0}€"],
            'JPY has no decimals' => [1250, 'JPY', '￥1,250'],
            'BHD has three' => [1250, 'BHD', "\u{200F}1.250\u{00A0}د.ب.\u{200F}"],
            'USD' => [123456, 'USD', '$1,234.56'],
            'CHF' => [123456, 'CHF', "CHF\u{00A0}1" . IntlLocaleFormatsTest::swiss() . '234.56'],
            'BRL' => [1250, 'BRL', "R$\u{00A0}12,50"],
            'CAD keeps its own dollar sign' => [1250, 'CAD', 'CA$12.50'],
            'MXN' => [1250, 'MXN', 'MX$12.50'],
            'CNY is not the yen' => [1250, 'CNY', 'CN¥12.50'],
            'a currency missing from the table shows its code' => [1250, 'XTS', "XTS\u{00A0}12.50"],
            'negative' => [-1250, 'GBP', '-£12.50'],
        ];
    }

    #[DataProvider('amounts')]
    public function testMoneyIsWrittenTheWayItsCurrencyIs(int $minorUnits, string $currency, string $expected): void
    {
        self::assertSame($expected, new CurrencyFormats()->format(new Money($minorUnits, $currency)));
    }

    public function testEachCurrencyHasItsOwnNumberOfDecimals(): void
    {
        $formats = new CurrencyFormats();

        self::assertSame([2, 0, 3], [$formats->fractionDigits('GBP'), $formats->fractionDigits('JPY'), $formats->fractionDigits('BHD')]);
    }
}
