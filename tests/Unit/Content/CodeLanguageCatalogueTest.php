<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Content;

use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Tests\Support\LosingHighlighter;
use SightPress\Core\Tests\Support\WordHighlighter;
use SightPress\Module\Block\CodeLanguage;
use SightPress\Module\Block\CodeToken;
use SightPress\Module\Block\CodeTokenKind;
use stdClass;

#[CoversClass(CodeLanguageCatalogue::class)]
#[UsesNamespace('SightPress\Core')]
final class CodeLanguageCatalogueTest extends TestCase
{
    public function testFindsLanguagesByIdAndAliasInTheOrderOfTheirNames(): void
    {
        $catalogue = new CodeLanguageCatalogue([new CodeLanguage('yaml', 'YAML', ['yml']), new CodeLanguage('c++', 'C++')]);

        self::assertSame(['c++' => 'C++', 'yaml' => 'YAML'], $catalogue->labels());
        self::assertSame('yaml', $catalogue->get('yml')?->id);
        self::assertNull($catalogue->get('cobol'));
    }

    public function testAlwaysGivesTheCodeExactly(): void
    {
        $catalogue = new CodeLanguageCatalogue([
            new CodeLanguage('plain', 'Plain'),
            new CodeLanguage('good', 'Good', [], WordHighlighter::class),
            new CodeLanguage('bad', 'Bad', ['worse'], LosingHighlighter::class),
        ]);

        self::assertSame([], $catalogue->tokens('', 'good'));
        self::assertEquals([new CodeToken('<b>'), new CodeToken(' '), new CodeToken('x', CodeTokenKind::Keyword)], $catalogue->tokens('<b> x', 'good'));
        foreach (['plain', 'bad', 'worse', 'cobol'] as $language) {
            self::assertEquals([new CodeToken('<b> x')], $catalogue->tokens('<b> x', $language), $language);
        }
        self::assertEquals([new CodeToken('fail')], $catalogue->tokens('fail', 'bad'), 'a highlighter that throws');
    }

    public function testBuildsHighlightersOnceFromTheSite(): void
    {
        $built = 0;
        $catalogue = new CodeLanguageCatalogue([new CodeLanguage('good', 'Good', [], WordHighlighter::class)], static function () use (&$built): WordHighlighter {
            ++$built;

            return new WordHighlighter();
        });
        $catalogue->tokens('x', 'good');
        $catalogue->tokens('y', 'good');
        $wrong = new CodeLanguageCatalogue([new CodeLanguage('good', 'Good', [], WordHighlighter::class)], static fn (): stdClass => new stdClass());

        self::assertSame(1, $built);
        self::assertEquals([new CodeToken('x')], $wrong->tokens('x', 'good'));
    }

    public function testTheSitesModulesAddLanguages(): void
    {
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));
        $registry->addCodeLanguage('acme', new CodeLanguage('acme-script', 'Acme Script', [], WordHighlighter::class));
        $catalogue = CodeLanguageCatalogue::fromRegistry($registry, new ContainerBuilder()->build());

        self::assertSame('Acme Script', $catalogue->labels()['acme-script']);
        self::assertSame('PHP', $catalogue->labels()['php']);
        self::assertEquals([new CodeToken('x', CodeTokenKind::Keyword)], $catalogue->tokens('x', 'acme-script'));
    }
}
