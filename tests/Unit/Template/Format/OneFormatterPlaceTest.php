<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Format;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Dates and numbers are formatted in one place (ADR-0091), so the format locale rule can't be skipped.
 */
#[CoversNothing]
final class OneFormatterPlaceTest extends TestCase
{
    private const array ALLOWED = ['Template/Format/IntlLocaleFormats.php', 'Template/Format/CurrencyFormats.php'];

    public function testOnlyTheFormatClassesBuildIntlFormatters(): void
    {
        $src = dirname(__DIR__, 4) . '/src/';
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($src));
            $code = (string) file_get_contents($file->getPathname());
            if (!in_array($path, self::ALLOWED, true) && preg_match('/new \\\\?(IntlDateFormatter|NumberFormatter|IntlDatePatternGenerator)\b|(IntlDateFormatter|NumberFormatter)::create\(|\b(datefmt|numfmt)_create\(/', $code) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found, 'Use LocaleFormats (Template\Format\IntlLocaleFormats) or MoneyFormatter instead.');
    }
}
