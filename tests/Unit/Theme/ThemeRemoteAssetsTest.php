<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\Theme\Theme;
use SightPress\Core\Theme\ThemeRemoteAssets;
use SightPress\Core\Theme\ThemeTokens;

#[CoversClass(ThemeRemoteAssets::class)]
#[UsesNamespace('SightPress\Core\Theme')]
final class ThemeRemoteAssetsTest extends TestCase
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

    /**
     * @param list<string> $expected "line N loads X" for each problem
     */
    #[DataProvider('sources')]
    public function testFindsWhatATemplateOrAStylesheetLoadsFromAnotherServer(string $file, string $source, array $expected): void
    {
        $this->directory->write($file, $source);

        self::assertSame(
            array_map(static fn (string $what): string => $file . ' ' . $what, $expected),
            array_map(static fn (string $problem): string => explode(' from another server', $problem)[0], $this->problems()),
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function sources(): iterable
    {
        $css = 'assets/css/site.css';
        yield 'import, text' => [$css, "p{}\n@import \"https://fonts.googleapis.com/css2?family=Inter\";", ['line 2 loads @import https://fonts.googleapis.com/css2?family=Inter']];
        yield 'import, url' => [$css, '@IMPORT url(//cdn.example/a.css);', ['line 1 loads @import //cdn.example/a.css']];
        yield 'import, src' => [$css, '@import src("https://cdn.example/a.css");', ['line 1 loads @import https://cdn.example/a.css']];
        yield 'import, own file' => [$css, '@import "base.css"; @import url("./more.css");', []];
        yield 'url' => [$css, "@font-face {\n  src: local('x'), url( 'http://cdn.example/x.woff2' );\n}", ['line 2 loads http://cdn.example/x.woff2']];
        yield 'two on one line' => [$css, 'a{background:url(https://a.example/1)}b{background:url("\\\\b.example/2")}', ['line 1 loads https://a.example/1']];
        yield 'own files, data and fragments' => [$css, 'a{background:url(../img/a.png),url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\'/%3E"),url(#a),url(/assets/b.png)}', []];
        yield 'image-set' => [$css, 'a{background:image-set("https://cdn.example/a.png" 1x, url(//cdn.example/b.png) 2x, "c.png" 3x)}', ['line 1 loads https://cdn.example/a.png', 'line 1 loads //cdn.example/b.png']];
        yield 'escapes' => [$css, '@import "\68 ttps://cdn.example/a.css"; a{background:u\rl(\2f\2f cdn.example/b)}', ['line 1 loads @import https://cdn.example/a.css', 'line 1 loads //cdn.example/b']];
        yield 'escapes that are no letter' => [$css, 'a::before{content:"\2014 \"\0"} b{background:url(https://b.example/)}', ['line 1 loads https://b.example/']];
        yield 'comments' => [$css, "/* don't @import url(https://a.example/) */\na{content:'/*'} b{background:url(https://b.example/)} /* url(https://c.example/)", ['line 2 loads https://b.example/']];
        yield 'namespaces' => [$css, '@namespace svg url(http://www.w3.org/2000/svg);', []];

        $twig = 'templates/master.html.twig';
        yield 'script' => [$twig, "<head>\n<script async src=\"https://cdn.example/a.js\"></script>", ['line 2 loads <script> https://cdn.example/a.js']];
        yield 'script, no quotes' => [$twig, '<SCRIPT SRC=//cdn.example/a.js></SCRIPT>', ['line 1 loads <script> //cdn.example/a.js']];
        yield 'script, entity' => [$twig, '<script src="https&colon;//cdn.example/a.js"></script>', ['line 1 loads <script> https://cdn.example/a.js']];
        yield 'script, Twig text' => [$twig, '<script src="{{ debug ? "https://cdn.example/a.js" : asset(\'js/site.js\') }}" nonce="{{ csp_nonce() }}"></script>', ['line 1 loads <script> https://cdn.example/a.js']];
        yield 'own script' => [$twig, '<script type="module" src="{{ asset(\'js/site.js\') }}"></script>', []];
        yield 'stylesheet' => [$twig, "<link rel='Stylesheet' href='https://fonts.googleapis.com/css2?family=Inter'>", ['line 1 loads <link> https://fonts.googleapis.com/css2?family=Inter']];
        yield 'connecting' => [$twig, '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>', ['line 1 loads <link> https://fonts.gstatic.com']];
        yield 'links that load nothing' => [$twig, '<link rel="canonical" href="https://example.org/"><link href="https://example.org/"><a href="https://example.org/">x</a>', []];
        yield 'after a Twig condition' => [$twig, '<html {% if a > b %}class="x"{% endif %} data-x="{{ c > d }}"><img alt="" src="https://cdn.example/a.png">', ['line 1 loads <img> https://cdn.example/a.png']];
        yield 'srcset' => [$twig, '<img alt="" src="/a.png" srcset="/a.png 1x, https://cdn.example/b.png 2x">', ['line 1 loads <img> https://cdn.example/b.png 2x']];
        yield 'frame and media' => [$twig, '<iframe src="https://a.example/"></iframe><video poster="//b.example/p.png"></video>', ['line 1 loads <iframe> https://a.example/', 'line 1 loads <video> //b.example/p.png']];
        yield 'style attribute' => [$twig, '<p style="background: url(&quot;https://cdn.example/a.png&quot;)">', ['line 1 loads https://cdn.example/a.png']];
        yield 'style element' => [$twig, "<p>\n<style nonce=\"{{ csp_nonce() }}\">\n@import 'https://cdn.example/a.css';\n</style>", ['line 3 loads @import https://cdn.example/a.css']];
        yield 'comments in templates' => [$twig, "{# <script src=\"https://a.example/\"></script> #}\n<!-- <img src=\"https://b.example/\"> -->\n<script src=\"https://c.example/\"></script>", ['line 3 loads <script> https://c.example/']];

        yield 'svg' => ['assets/img/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="#a"/><image href="https://cdn.example/a.png"/><path fill="url(https://cdn.example/b.svg#p)" stroke="url(#c)"/></svg>', ['line 1 loads <image> https://cdn.example/a.png', 'line 1 loads https://cdn.example/b.svg#p']];
        yield 'other files are not read' => ['assets/js/site.js', '// @import url(https://a.example/)', []];
    }

    public function testChecksTheValuesOfThemeJson(): void
    {
        self::assertSame(
            ['theme.json ("typography.family-body") loads //cdn.example/x from another server, which would learn who reads the site and is blocked on every page. Put the file in the theme\'s assets/ folder and use that copy.'],
            $this->problems(new ThemeTokens([], [], [], [], ['typography' => ['size-base' => '1rem', 'family-body' => 'url(//cdn.example/x)'], 'spacing' => [], 'radius' => [], 'focus' => []])),
        );
    }

    /**
     * @return list<string>
     */
    private function problems(ThemeTokens $tokens = new ThemeTokens([], [])): array
    {
        $directory = $this->directory->path;
        \assert($directory !== '');

        return new ThemeRemoteAssets()->problems(new Theme('acme', 'Acme', '1.0.0', $directory, $tokens));
    }
}
