<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use SightPress\Core\Tests\Support\Text;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(Translations::class)]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Tenant')]
final class TranslationsTest extends TestCase
{
    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $this->directory->write('messages.pt-BR.xlf', self::xliff('pt-BR', ['Go to the home page' => 'Ir para a página inicial', '{count, plural, one {# page} other {# pages}}' => '{count, plural, one {# página} other {# páginas}}', 'Not yet' => '']));
        $this->directory->write('admin.cy.xlf', self::xliff('cy', ['Save' => 'Cadw']));
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testTranslatesAndFallsBackToTheEnglishText(): void
    {
        $translations = Translations::fromDirectories([$this->directory->path, '/does/not/exist']);

        self::assertSame('Ir para a página inicial', Text::of($translations->translate('Go to the home page', [], 'pt-BR')));
        self::assertSame('Go to the home page', Text::of($translations->translate('Go to the home page', [], 'cy')));
        self::assertSame('Cadw', Text::of($translations->translate('Save', [], 'cy', 'admin')));
        self::assertSame('Save', Text::of($translations->translate('Save', [], 'pt-BR', 'admin')));
    }

    public function testFormatsPluralsAndPlaceholdersInTheViewersLanguage(): void
    {
        $translations = Translations::fromDirectories([$this->directory->path]);
        $plural = '{count, plural, one {# page} other {# pages}}';

        self::assertSame('1 page', Text::of($translations->translate($plural, ['count' => 1], 'en-GB')));
        self::assertSame('3 pages', Text::of($translations->translate($plural, ['count' => 3], 'en-GB')));
        self::assertSame('2 páginas', Text::of($translations->translate($plural, ['count' => 2], 'pt-BR')));
        self::assertSame('Hello, Ada', Text::of($translations->translate('Hello, {name}', ['name' => 'Ada'], 'en-GB')));
        self::assertSame('Broken {', Text::of($translations->translate('Broken {', ['x' => 1], 'en-GB')), 'invalid patterns are shown as they are');
    }

    public function testUsesTheClosestCatalogueAndTranslatesTheValuesToo(): void
    {
        $translations = Translations::fromDirectories([$this->directory->path], 'en-GB');

        self::assertSame(['en-GB', 'pt-BR'], $translations->locales(), 'never a language without a region');
        self::assertSame('en-GB', $translations->defaultLocale());
        self::assertSame('pt-BR', $translations->catalogueLocale('pt-PT'), 'the same language in another region');
        self::assertSame('en-GB', $translations->catalogueLocale('de-DE'));
        self::assertSame('Ir para a página inicial', $translations->translate(new \SightPress\Core\Template\Message('Go to the home page'), [], 'pt-PT'));
        self::assertSame('Espanhol', $translations->translate(new \SightPress\Core\Template\LanguageName('es'), [], 'pt-BR'));
        self::assertSame('Go: ir para a página inicial, 1, , ', $translations->translate('Go: {a}, {b}, {c}, {d}', [
            'a' => new \SightPress\Core\Template\Message('Go to the home page')->lowerFirst(),
            'b' => true,
            'c' => new class () implements \Stringable {
                public function __toString(): string
                {
                    return '';
                }
            },
            'd' => [],
        ], 'pt-BR'));
    }

    public function testLooksInTheRegionTheParentRegionTheLanguageAndEnglish(): void
    {
        $translations = Translations::fromDirectories([$this->layout()]);
        $text = static fn (string $text, string $locale, string $domain = 'messages'): string => $translations->translate($text, [], $locale, $domain);

        self::assertSame(['en-GB', 'de-DE', 'en-US', 'es-419', 'es-AR', 'es-ES', 'pt-PT'], $translations->locales());
        // text => locale => what it says
        foreach ([
            'File' => ['es-AR' => 'Archivo', 'es-MX' => 'Archivo', 'es-ES' => 'Fichero', 'es' => 'Fichero', 'es-GQ' => 'Fichero', 'pt-AO' => 'Ficheiro', 'de-LI' => 'Datei', 'fr-FR' => 'File'],
            'Use' => ['es-AR' => 'Usá', 'es-MX' => 'Usa', 'es-419' => 'Usa'],
            'Colour' => ['en-US' => 'Color', 'en-GB' => 'Colour', 'en-AU' => 'Colour', 'pt-BR' => 'Cor'],
            'Nowhere' => ['es-AR' => 'Nowhere'],
        ] as $source => $expected) {
            foreach ($expected as $locale => $translation) {
                self::assertSame($translation, $text($source, $locale), $source . ' in ' . $locale);
            }
        }
        foreach (['es-MX' => 'es-419', 'es-GQ' => 'es-ES', 'es' => 'es-ES', 'pt-AO' => 'pt-PT', 'de-LI' => 'de-DE', 'en' => 'en-GB', 'fr-FR' => 'en-GB'] as $locale => $region) {
            self::assertSame($region, $translations->catalogueLocale($locale), $locale);
        }
        self::assertSame('Evento', $text('Event', 'pt-BR', 'old'), 'a package in the old layout serves the closest region');
    }

    public function testDraftsAreNeitherUsedNorOfferedUnlessAskedFor(): void
    {
        $folder = $this->layout();
        $this->directory->write('layout/offered.php', "<?php return ['en-GB', 'es-ES', 'pt-PT', 7];");
        $translations = Translations::fromDirectories([$folder]);

        self::assertSame(['en-GB', 'es-ES', 'pt-PT'], $translations->locales());
        self::assertSame(['es-ES', 'en-GB'], [$translations->catalogueLocale('es-AR'), $translations->catalogueLocale('de-DE')]);
        self::assertSame(['Fichero', 'File', 'Colour'], [
            $translations->translate('File', [], 'es-AR'),
            $translations->translate('File', [], 'de-DE'),
            $translations->translate('Colour', [], 'en-US'),
        ]);
        self::assertSame('en-GB', Translations::fromDirectories([$folder], 'de-DE')->locales()[0], 'nor as the tenant\'s language');

        $drafts = Translations::fromDirectories([$folder], drafts: true);
        self::assertContains('de-DE', $drafts->locales());
        self::assertSame('Datei', $drafts->translate('File', [], 'de-DE'));
    }

    public function testTheTenantsLanguageComesBeforeEnglish(): void
    {
        $translations = Translations::fromDirectories([$this->layout()], 'pt');

        self::assertSame(['pt', 'pt-PT'], [$translations->defaultLocale(), $translations->locales()[0]]);
        self::assertSame('Ficheiro', $translations->translate('File', [], 'fr-FR'));
        self::assertSame('fi', Translations::fromDirectories([], 'fi')->locales()[0], 'a language nothing is translated into');
    }

    public function testValuesAreWrittenAsTheRegionChosenOrTheLanguageOfTheText(): void
    {
        $this->directory->write('admin.cy.xlf', self::xliff('cy', ['{n, plural, other {# pages}}' => '{n, plural, zero {dim} two {dwy} other {#}}']));
        $translations = Translations::fromDirectories([$this->layout(), $this->directory->path]);

        self::assertSame('dwy', $translations->translate('{n, plural, other {# pages}}', ['n' => 2], 'cy', 'admin'), 'a module\'s own language');
        self::assertSame('12.500', $translations->translate('{n, number}', ['n' => 12500], 'de-AT', 'other'));
    }

    private function layout(): string
    {
        foreach ([
            'messages.en' => ['File' => 'File', 'Colour' => 'Colour', 'Use' => 'Use'],
            'messages.en-GB' => [],
            'messages.en-US' => ['Colour' => 'Color'],
            'messages.es' => ['File' => 'Fichero', 'Use' => 'Usa'],
            'messages.es-ES' => [],
            'messages.es-419' => ['File' => 'Archivo'],
            'messages.es-AR' => ['Use' => 'Usá'],
            'messages.pt' => ['File' => 'Ficheiro', 'Colour' => 'Cor'],
            'messages.pt-PT' => [],
            'messages.de' => ['File' => 'Datei'],
            'messages.de-DE' => [],
            'old.pt-PT' => ['Event' => 'Evento'],
        ] as $name => $units) {
            $this->directory->write('layout/' . $name . '.xlf', self::xliff(explode('.', $name)[1], $units));
        }

        return $this->directory->path . '/layout/';
    }

    /**
     * @param array<string, string> $units
     */
    private static function xliff(string $locale, array $units): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en-GB" trgLang="' . $locale . '"><file id="f">';
        foreach ($units as $source => $target) {
            $xml .= '<unit id="' . md5($source) . '"><segment><source>' . htmlspecialchars($source) . '</source><target>' . htmlspecialchars($target) . '</target></segment></unit>';
        }

        return $xml . '</file></xliff>';
    }
}
