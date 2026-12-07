<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\Theme\ThemeBlockingScripts;

#[CoversClass(ThemeBlockingScripts::class)]
#[UsesClass(TemplatePaths::class)]
final class ThemeBlockingScriptsTest extends TestCase
{
    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testCoreAndTheDefaultThemeLoadNoScriptThatBlocksRendering(): void
    {
        self::assertSame([], new ThemeBlockingScripts()->problems(TemplatePaths::core()));
        self::assertSame([], new ThemeBlockingScripts()->problems(TemplatePaths::defaultTheme() . '/templates'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonBlocking(): iterable
    {
        yield 'defer' => ['<script src="{{ asset(\'js/site.js\') }}" defer></script>'];
        yield 'defer first, on its own line' => ["<script\n    defer\n    src=\"/assets/js/site.js\"></script>"];
        yield 'async' => ['<script async src="/assets/js/site.js"></script>'];
        yield 'module' => ['<script type="module" src="/assets/js/site.js"></script>'];
        yield 'module, unquoted' => ['<script type=module src=/assets/js/site.js></script>'];
        yield 'inline JSON-LD' => ['<script type="application/ld+json">{"@type": "Thing"}</script>'];
        yield 'inline' => ['<script>document.documentElement.className = "js";</script>'];
        yield 'in a Twig comment' => ['{# <script src="/old.js"></script> #}'];
        yield 'not a script' => ['<scripture src="/a.js"></scripture>'];
    }

    #[DataProvider('nonBlocking')]
    public function testScriptsThatDontBlockRenderingPass(string $template): void
    {
        $this->directory->write('templates/master.html.twig', $template);

        self::assertSame([], new ThemeBlockingScripts()->problems($this->directory->path . '/templates'));
    }

    public function testEveryScriptThatBlocksRenderingIsNamed(): void
    {
        $this->directory->write('templates/master.html.twig', "<script src=\"/assets/js/a.js\"></script>\n<script data-x=\"{{ x > 1 ? 'defer' : '' }}\" src=\"/b.js\"></script>");
        $this->directory->write('templates/layouts/home.html.twig', '<script src="/c.js" data-deferred></script>');
        $this->directory->write('templates/readme.md', '<script src="/not-a-template.js"></script>');

        self::assertSame([
            'templates/layouts/home.html.twig loads a script that blocks rendering: add defer (or type="module") to <script src="/c.js" data-deferred>.',
            'templates/master.html.twig loads a script that blocks rendering: add defer (or type="module") to <script data-x="{{ x > 1 ? \'defer\' : \'\' }}" src="/b.js">.',
            'templates/master.html.twig loads a script that blocks rendering: add defer (or type="module") to <script src="/assets/js/a.js">.',
        ], new ThemeBlockingScripts()->problems($this->directory->path . '/templates/'));
    }

    public function testAThemeWithoutTemplatesHasNothingToCheck(): void
    {
        self::assertSame([], new ThemeBlockingScripts()->problems($this->directory->path . '/templates'));
    }
}
