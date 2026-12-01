<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\XliffCatalogues;
use SightPress\Core\Template\XliffLoader;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(XliffCatalogues::class)]
#[UsesClass(XliffLoader::class)]
final class XliffCataloguesTest extends TestCase
{
    public function testReadsEachLanguageWhenItIsNeededAndOnlyOnce(): void
    {
        $directory = new TemporaryDirectory();
        $path = $directory->write('messages.es.xlf', '<?xml version="1.0"?><xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en-GB" trgLang="es"><file id="f"><unit id="u"><segment><source>Save</source><target>Guardar</target></segment></unit></file></xliff>');
        $catalogues = new XliffCatalogues(['es' => [['messages', $path]], 'pt' => [['messages', '/nowhere']]]);

        self::assertSame([], $catalogues->getCatalogues());
        $spanish = $catalogues->getCatalogue('es');
        $directory->remove();
        self::assertSame($spanish, $catalogues->getCatalogue('es'));
        self::assertSame('Guardar', $spanish->get('Save'));
        self::assertFalse($catalogues->getCatalogue('es-AR')->defines('Save'), 'no file falls back to another one');
        self::assertSame('en-GB', $catalogues->getCatalogue()->getLocale());
        self::assertCount(3, $catalogues->getCatalogues());
    }
}
