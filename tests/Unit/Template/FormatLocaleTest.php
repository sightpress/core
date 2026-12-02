<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\FormatLocale;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tests\Support\PageFixture;

#[CoversClass(FormatLocale::class)]
#[CoversClass(Viewer::class)]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure\Crypto')]
final class FormatLocaleTest extends TestCase
{
    public function testAPublicPageIsInItsOwnLocaleOnlyWhenTheSiteHasMoreThanOne(): void
    {
        $one = PageFixture::site(['en-GB']);
        $two = PageFixture::site(['en-GB', 'pt']);

        // A signed-in member who chose fr-CA still reads a one-language site's dates in its language.
        self::assertSame('en-GB', FormatLocale::ofPage($one, 'fr-CA'));
        self::assertSame('en-GB', FormatLocale::ofPage($one, null));
        self::assertSame('pt', FormatLocale::ofPage($two, 'pt'));
        self::assertSame('en-GB', FormatLocale::ofPage($two, ''));
        // A locale the site isn't written in (any more) is never used.
        self::assertSame('en-GB', FormatLocale::ofPage($two, 'fr'));
    }

    public function testAPersonGetsTheRegionOfTheAdminLanguageTheyAreShown(): void
    {
        $locales = new FormatLocale($this->translations(['en-GB', 'de-CH', 'pt-PT']));

        self::assertSame('de-CH', $locales->of(new Viewer('de-CH', 'UTC')));
        self::assertSame('pt-PT', $locales->of(new Viewer('pt-BR', 'UTC')));
        // Not offered yet: the admin is in en-GB, and so are its dates.
        self::assertSame('en-GB', $locales->of(new Viewer('fr-CA', 'UTC')));
        // A page viewer follows the page, whatever the admin offers.
        self::assertSame('fr-CA', $locales->of(Viewer::forPage('fr-CA', 'UTC')));
        self::assertTrue(Viewer::forPage('fr-CA', 'UTC')->page);
    }

    public function testWithOnlyOneAdminLanguageEveryoneGetsIt(): void
    {
        $locales = new FormatLocale($this->translations(['en-GB']));

        self::assertSame('en-GB', $locales->of(new Viewer('de-CH', 'UTC')));
        self::assertSame('en-GB', $locales->of(new Viewer('en-US', 'UTC')));
    }

    public function testWithoutCataloguesTheViewersLocaleIsUsedAsItIs(): void
    {
        self::assertSame('ja-JP', new FormatLocale()->of(new Viewer('ja-JP', 'UTC')));
    }

    /**
     * @param list<string> $regions
     */
    private function translations(array $regions): Translations
    {
        $folder = sys_get_temp_dir() . '/sp-format-locale-' . bin2hex(random_bytes(4));
        mkdir($folder);
        foreach ($regions as $region) {
            file_put_contents($folder . '/messages.' . $region . '.xlf', sprintf('<?xml version="1.0" encoding="UTF-8"?><xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en-GB" trgLang="%s"><file id="messages"></file></xliff>', $region));
        }
        $translations = Translations::fromDirectories([$folder]);
        $files = glob($folder . '/*');
        array_map(unlink(...), $files === false ? [] : $files);
        rmdir($folder);

        return $translations;
    }
}
