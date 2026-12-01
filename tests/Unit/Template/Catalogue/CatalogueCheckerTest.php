<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Catalogue;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\Catalogue\CatalogueCheck;
use SightPress\Core\Template\Catalogue\CatalogueChecker;
use SightPress\Core\Template\Catalogue\CatalogueFile;
use SightPress\Core\Template\Catalogue\CatalogueStatus;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(CatalogueChecker::class)]
#[CoversClass(CatalogueCheck::class)]
#[CoversClass(CatalogueFile::class)]
#[CoversClass(CatalogueStatus::class)]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Tenant')]
final class CatalogueCheckerTest extends TestCase
{
    private const array ENGLISH = ['File' => 'File', 'Hello {name}' => 'Hello {name}', '{n, plural, one {# page} other {# pages}}' => '{n, plural, one {# page} other {# pages}}'];

    private const array SPANISH = ['File' => 'Fichero', 'Hello {name}' => 'Hola, {name}', '{n, plural, one {# page} other {# pages}}' => '{n, plural, one {# página} other {# páginas}}'];

    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $this->catalogue('messages.en', self::ENGLISH, '');
        $this->catalogue('messages.en-GB', []);
        $this->catalogue('messages.es', self::SPANISH);
        $this->catalogue('messages.es-ES', []);
        $this->catalogue('messages.es-419', ['File' => 'Archivo'], 'translated');
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testAGoodFolderPasses(): void
    {
        $check = new CatalogueChecker()->check($this->directory->path);

        self::assertSame([], $check->problems);
        self::assertSame(
            [['messages.en-GB.xlf', 0, 100, true], ['messages.en.xlf', 3, 100, true], ['messages.es-419.xlf', 1, 0, true], ['messages.es-ES.xlf', 0, 100, true], ['messages.es.xlf', 3, 100, true]],
            array_map(static fn (CatalogueStatus $s): array => [$s->name, $s->texts, $s->percent(), $s->offered], $check->files),
        );
    }

    public function testSaysWhatIsOfferedAndThatItNeedsAFile(): void
    {
        $this->directory->write('offered.php', "<?php return ['en-GB', 'fr-FR'];");
        $check = new CatalogueChecker()->check($this->directory->path . '/');

        self::assertSame(['offered.php offers fr-FR, which has no file.'], $check->problems);
        self::assertSame([true, true, false, false, false], array_map(static fn (CatalogueStatus $s): bool => $s->offered, $check->files));
    }

    public function testFlagsWhatIsWrongInALanguageFile(): void
    {
        $this->catalogue('messages.es', ['File' => '', 'Hello {name}' => 'Hola', 'Gone' => 'Ya no', '{n, plural, one {# page} other {# pages}}' => '{n, plural, one {# página} other {# páginas}'], target: 'es-ES');

        self::assertSame([
            'messages.es.xlf: its trgLang is "es-ES"; it must be "es", as in the file\'s name.',
            'messages.es.xlf: no translation of "File".',
            'messages.es.xlf: the translation of "Hello {name}" has other placeholders, choices or tags: "Hola".',
            'messages.es.xlf: translates "Gone", which isn\'t in messages.en.xlf.',
            'messages.es.xlf: the translation of "{n, plural, one {# page} other {# pages}}" can\'t be read as a message: "{n, plural, one {# página} other {# páginas}".',
        ], new CatalogueChecker()->check($this->directory->path)->problems);
    }

    public function testFlagsWhatARegionFileDoesNotNeed(): void
    {
        $this->catalogue('messages.es-MX', ['File' => 'Archivo', 'Hello {name}' => '', 'Gone' => 'Ya no']);
        $this->catalogue('messages.es-AR', ['Hello {name}' => 'Hola, {name}']);
        $this->catalogue('messages.en-US', ['File' => 'File']);
        $this->catalogue('messages.fr', ['File' => 'Fichier', 'Hello {name}' => '{name}', '{n, plural, one {# page} other {# pages}}' => '{n, plural, other {#}}']);

        self::assertSame([
            'messages.en-US.xlf: "File" is the same as without this file; leave it out.',
            'messages.es-AR.xlf: "Hello {name}" is the same as without this file; leave it out.',
            'messages.es-MX.xlf: "File" is the same as without this file; leave it out.',
            'messages.es-MX.xlf: "Hello {name}" has no text; leave it out instead.',
            'messages.es-MX.xlf: translates "Gone", which isn\'t in messages.en.xlf.',
        ], new CatalogueChecker()->check($this->directory->path)->problems);
    }

    public function testATextNeitherTheParentNorTheLanguageHasComesFromTheEnglishText(): void
    {
        $this->catalogue('messages.es', array_diff_key(self::SPANISH, ['File' => 1]));
        $this->catalogue('messages.es-AR', ['File' => 'File']);
        $this->catalogue('messages.es-419', []);

        self::assertContains('messages.es-AR.xlf: "File" is the same as without this file; leave it out.', new CatalogueChecker()->check($this->directory->path)->problems);
    }

    public function testAPackageInTheOldLayoutHasCompleteRegionFiles(): void
    {
        $this->catalogue('acme.en-GB', ['Event' => 'Event', 'Day' => 'Day']);
        $this->catalogue('acme.pt-PT', ['Event' => 'Evento']);

        self::assertSame(['acme.pt-PT.xlf: no translation of "Day".'], new CatalogueChecker()->check($this->directory->path)->problems);
    }

    public function testFlagsBrokenAndDoubledAndMissingFiles(): void
    {
        $this->directory->write('messages.fr.xlf', '<xliff');
        $this->directory->write('messages.pt.xlf', str_replace('</file>', self::unit('File', 'Outro', 'final') . '</file>', self::xliff('pt', self::SPANISH, 'final')));
        $this->catalogue('acme.pt', ['Event' => 'Evento']);
        $check = new CatalogueChecker()->check($this->directory->path);

        self::assertEqualsCanonicalizing([
            'messages.fr.xlf: not valid XML.',
            'messages.pt.xlf: "File" is in it more than once.',
            'acme.en.xlf is missing: the English file has every text of "acme".',
        ], $check->problems);
        self::assertSame(['There are no catalogues (<domain>.<locale>.xlf) in /nowhere.'], new CatalogueChecker()->check('/nowhere')->problems);
    }

    /**
     * @param array<string, string> $units
     */
    private function catalogue(string $name, array $units, string $state = 'final', ?string $target = null): void
    {
        $this->directory->write($name . '.xlf', self::xliff($target ?? explode('.', $name)[1], $units, $state));
    }

    /**
     * @param array<string, string> $units
     */
    private static function xliff(string $locale, array $units, string $state): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en-GB" trgLang="' . $locale . '"><file id="f">';
        foreach ($units as $source => $target) {
            $xml .= self::unit($source, $target, $state);
        }

        return $xml . '</file></xliff>';
    }

    private static function unit(string $source, string $target, string $state): string
    {
        return '<unit id="u' . md5($source) . '"><segment' . ($state === '' ? '' : ' state="' . $state . '"') . '><source>' . htmlspecialchars($source) . '</source><target>' . htmlspecialchars($target) . '</target></segment></unit>';
    }
}
