<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Format;

use NumberFormatter;
use SightPress\Module\Money\Money;
use SightPress\Module\Money\MoneyFormatter;

/**
 * Money in one fixed format per currency (D54, gap 16): the way the country that issues it writes it, whatever the
 * page's or the person's language. `1250 GBP` is "£12.50" everywhere, `1250 EUR` "12,50 €", `1250 JPY` "￥1,250".
 *
 * The currency gives its own number of decimals (none for `JPY`, three for `BHD`). Dollars, pesos and yuan other than
 * `USD` and `JPY` keep their international symbol (`CA$`, `MX$`, `CN¥`), because the same amount may sit next to
 * another dollar on the page. A currency missing from the table is written with its code: "XYZ 12.50".
 */
final class CurrencyFormats implements MoneyFormatter
{
    /**
     * The CLDR locale of each currency's issuing country, or the agreed one for a shared currency (`EUR`).
     */
    public const array LOCALES = [
        'AED' => 'ar-AE-u-nu-latn', 'ALL' => 'sq-AL', 'ARS' => 'es-AR', 'AUD' => 'en-AU', 'BAM' => 'bs-BA',
        'BGN' => 'bg-BG', 'BHD' => 'ar-BH-u-nu-latn', 'BRL' => 'pt-BR', 'CAD' => 'en-CA', 'CHF' => 'de-CH',
        'CLP' => 'es-CL', 'CNY' => 'zh-CN', 'COP' => 'es-CO', 'CZK' => 'cs-CZ', 'DKK' => 'da-DK', 'EUR' => 'de-DE',
        'GBP' => 'en-GB', 'HKD' => 'zh-HK', 'HUF' => 'hu-HU', 'ILS' => 'he-IL', 'INR' => 'en-IN', 'ISK' => 'is-IS',
        'JPY' => 'ja-JP', 'KRW' => 'ko-KR', 'KWD' => 'ar-KW-u-nu-latn', 'MDL' => 'ro-MD', 'MKD' => 'mk-MK',
        'MXN' => 'es-MX', 'NOK' => 'nb-NO', 'NZD' => 'en-NZ', 'PEN' => 'es-PE', 'PLN' => 'pl-PL', 'RON' => 'ro-RO',
        'RSD' => 'sr-Latn-RS', 'SAR' => 'ar-SA-u-nu-latn', 'SEK' => 'sv-SE', 'SGD' => 'en-SG', 'TRY' => 'tr-TR',
        'UAH' => 'uk-UA', 'USD' => 'en-US', 'UYU' => 'es-UY', 'ZAR' => 'en-ZA',
    ];

    /** Symbols other currencies share in their own country, replaced with the international one. */
    private const array SYMBOLS = [
        'ARS' => 'AR$', 'AUD' => 'A$', 'CAD' => 'CA$', 'CLP' => 'CLP$', 'CNY' => 'CN¥', 'COP' => 'COL$', 'HKD' => 'HK$',
        'MXN' => 'MX$', 'NZD' => 'NZ$', 'SGD' => 'S$', 'UYU' => 'UY$',
    ];

    /** @var array<string, NumberFormatter> */
    private array $formatters = [];

    public function format(Money $money): string
    {
        $formatter = $this->formatters[$money->currency] ??= self::formatter($money->currency);
        $digits = (int) $formatter->getAttribute(NumberFormatter::FRACTION_DIGITS);

        return (string) $formatter->formatCurrency($money->minorUnits / 10 ** $digits, $money->currency);
    }

    /**
     * How many decimals the currency has: `2` for `GBP`, `0` for `JPY`, `3` for `BHD`.
     */
    public function fractionDigits(string $currency): int
    {
        return (int) ($this->formatters[$currency] ??= self::formatter($currency))->getAttribute(NumberFormatter::FRACTION_DIGITS);
    }

    private static function formatter(string $currency): NumberFormatter
    {
        $formatter = new NumberFormatter(self::LOCALES[$currency] ?? 'en-GB', NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        if (isset(self::SYMBOLS[$currency])) {
            $formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, self::SYMBOLS[$currency]);
        }
        if (!isset(self::LOCALES[$currency])) {
            $formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, $currency);
        }

        return $formatter;
    }
}
