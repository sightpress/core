<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Http\CurrentRequest;
use SightPress\Core\Http\Security\CspNonce;
use SightPress\Core\Http\Security\GrantedPermissions;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Template\AssetUrls;
use SightPress\Core\Template\DateFormatter;
use SightPress\Core\Template\TemplateExtension;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Template\TextDirection;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\TwigFactory;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tests\Support\FakeModule;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\Money\Money;
use Twig\Error\RuntimeError;

#[CoversClass(TwigFactory::class)]
#[CoversClass(TemplateExtension::class)]
#[CoversClass(TemplateRenderer::class)]
#[CoversClass(TemplatePaths::class)]
#[UsesClass(CurrentRequest::class)]
#[UsesClass(CspNonce::class)]
#[UsesClass(GrantedPermissions::class)]
#[UsesClass(AssetUrls::class)]
#[UsesClass(DateFormatter::class)]
#[UsesClass(Translations::class)]
#[UsesClass(Viewer::class)]
#[UsesClass(\SightPress\Core\Template\ThemeSite::class)]
#[UsesClass(\SightPress\Core\Template\Format\IntlLocaleFormats::class)]
#[UsesClass(\SightPress\Core\Template\Format\CurrencyFormats::class)]
#[UsesClass(TextDirection::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Container\Services::class)]
#[UsesNamespace('SightPress\Core\Module')]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure\Crypto')]
final class TemplatingTest extends TestCase
{
    private TemporaryDirectory $directory;

    private ServerRequestInterface $request;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $d = $this->directory;
        $d->write('core/page.twig', 'core page');
        $d->write('core/layout.twig', 'core layout');
        $d->write('core/footer.twig', 'core footer');
        $d->write('default/templates/layout.twig', 'default layout + {% include "footer.twig" %}');
        $d->write('default/templates/modules/acme/card.twig', 'default theme card');
        $d->write('site/templates/page.twig', 'site page');
        $d->write('module/card.twig', 'module card');
        $d->write('module/list.twig', 'module list');
        $d->write('functions.twig', <<<'TWIG'
            <p title="{{ title }}">{{ title }}</p>
            <link href="{{ asset('css/site.css') }}">
            <script nonce="{{ csp_nonce() }}"></script>
            {{ t('Hello, {name}', {name: name}) }}
            {% if can('page.publish') %}publish{% else %}no publish{% endif %}
            {{ when|user_date }} / {{ when|user_datetime('short') }}
            <html lang="{{ current_locale() }}" dir="{{ text_direction(current_locale()) }}"> {{ text_direction('ar') }}
            [{{ t(none) }}{{ t('') }}] {{ current_path() }}
            modules: {{ module_enabled('acme') ? 'acme' : 'no acme' }} {{ module_enabled('acme.other') ? 'other' : 'no other' }}
            {% macro nonce() %}{{ csp_nonce() }}{% endmacro %}{{ _self.nonce() }}
            TWIG);

        $this->request = new ServerRequest('GET', '/admin/pages?state=draft')
            ->withAttribute(CspNonce::class, new CspNonce('abc+/='))
            ->withAttribute(GrantedPermissions::class, new GrantedPermissions(['page.publish']))
            ->withAttribute(Viewer::class, new Viewer('en-GB', 'Europe/London'));
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testTheSiteThemeWinsThenTheDefaultThemeThenCore(): void
    {
        $renderer = $this->renderer();

        self::assertSame('site page', $renderer->render($this->request, 'page.twig'));
        self::assertSame('default layout + core footer', $renderer->render($this->request, 'layout.twig'));
        self::assertSame('default theme card', $renderer->render($this->request, '@acme/card.twig'));
        self::assertSame('module list', $renderer->render($this->request, '@acme/list.twig'));
    }

    public function testFunctionsAndFiltersUseTheRequestAndOutputIsEscaped(): void
    {
        $html = $this->renderer(withFunctions: true)->render($this->request, 'functions.twig', [
            'title' => '<b>"Hi"</b>',
            'name' => 'Ada & Grace',
            'when' => new DateTimeImmutable('2026-07-01 23:30:00 UTC'),
            'none' => null,
        ]);

        self::assertStringContainsString('<p title="&lt;b&gt;&quot;Hi&quot;&lt;/b&gt;">&lt;b&gt;&quot;Hi&quot;&lt;/b&gt;</p>', $html);
        self::assertStringContainsString('<link href="/assets/css/site.css?v=1">', $html);
        self::assertStringContainsString('<script nonce="abc+/="></script>', $html);
        self::assertStringContainsString('Hello, Ada &amp; Grace', $html);
        self::assertStringContainsString('publish', $html);
        self::assertStringContainsString('2 July 2026 / 02/07/2026, 00:30', $html);
        self::assertStringContainsString('<html lang="en-GB" dir="ltr"> rtl', $html);
        self::assertStringContainsString('[] /admin/pages?state=draft', $html, 'nothing to translate is nothing');
        self::assertStringEndsWith('abc+/=', trim($html), 'csp_nonce() works inside macros');
        self::assertStringContainsString('modules: acme no other', $html);
    }

    public function testTheInterfaceLocaleIsTheRegionWhoseWordingTheViewerGets(): void
    {
        $this->directory->write('core/locale.twig', '{{ current_locale() }} {{ interface_locale() }}');
        $request = $this->request->withAttribute(Viewer::class, new Viewer('nl-NL', 'Europe/Amsterdam'));

        self::assertSame('nl-NL en-GB', $this->renderer()->render($request, 'locale.twig'), 'Dutch isn\'t offered: the wording is British English');
        self::assertSame('en-GB en-GB', $this->renderer()->render($this->request, 'locale.twig'));
    }

    public function testModuleEnabledFollowsTheSiteOfTheRequest(): void
    {
        $site = new \SightPress\Core\Tests\Support\ArrayContainer([ModuleRegistry::class => ModuleRegistry::register([])]);
        $request = $this->request->withAttribute(\SightPress\Core\Tenant\SiteContext::class, new \SightPress\Core\Tenant\SiteContext(\SightPress\Core\Tests\Support\SiteFixture::site(), $site));
        $html = $this->renderer(withFunctions: true)->render($request, 'functions.twig', [
            'title' => 't',
            'name' => 'n',
            'when' => new DateTimeImmutable('2026-07-01 23:30:00 UTC'),
            'none' => null,
        ]);
        self::assertStringContainsString('modules: no acme no other', $html, 'acme is off for this site');

        $extension = new TemplateExtension(new CurrentRequest(), new AssetUrls('/assets/', '1'), Translations::fromDirectories([]), new DateFormatter(), new Viewer('en-GB', 'UTC'));
        self::assertFalse($extension->moduleEnabled('acme'), 'outside a request and without the modules, nothing is on');
        self::assertNull($extension->privacyPolicyUrl(), 'nor is there a Privacy Policy');
    }

    public function testAnonymousVisitorsGetTheDefaults(): void
    {
        $request = new ServerRequest('GET', '/')->withAttribute(CspNonce::class, new CspNonce('n'));

        $html = $this->renderer(withFunctions: true)->render($request, 'functions.twig', [
            'title' => 't',
            'name' => 'n',
            'when' => new DateTimeImmutable('2026-07-01 23:30:00 UTC'),
            'none' => null,
        ]);

        self::assertStringContainsString('no publish', $html);
        self::assertStringContainsString('1 July 2026 / 01/07/2026, 23:30', $html, 'site default time zone is UTC here');
    }

    public function testThemesFormatDatesNumbersAndMoneyInTheFormatLocale(): void
    {
        $this->directory->write('core/formats.twig', implode('|', [
            '{{ when|format_date }}', '{{ when|format_date("short") }}', '{{ when|format_time }}', '{{ when|format_datetime("long", "short") }}',
            '{{ 1234.5|format_number }}', '{{ 1234.5|format_number(2) }}', '{{ 0.25|format_percent }}', '{{ 2621440|format_file_size }}',
            '{{ price|format_money }}', '{{ month_name(11) }}', '{{ month_name(11, "abbreviated", false) }}', '{{ weekday_name(1) }}',
            '{{ weekday_name(7, "narrow") }}', '{{ first_day_of_week() }}', '{{ t("For example {example}.", {example: date_example()}) }}',
            '{{ none|format_date }}{{ none|format_time }}{{ none|format_datetime }}{{ none|format_number }}{{ none|format_percent }}{{ none|format_file_size }}{{ none|format_money }}',
        ]));
        $request = $this->request->withAttribute(Viewer::class, Viewer::forPage('de-CH', 'Europe/Zurich'));

        $html = $this->renderer()->render($request, 'formats.twig', [
            'when' => new DateTimeImmutable('2026-11-27 14:05:00 UTC'),
            'price' => new Money(1250, 'EUR'),
            'none' => null,
        ]);

        $swiss = \SightPress\Core\Tests\Unit\Template\Format\IntlLocaleFormatsTest::swiss();
        self::assertSame(implode('|', [
            '27. November 2026', '27.11.26', '15:05', '27. November 2026 um 15:05', "1{$swiss}234.5", "1{$swiss}234.50", '25%', '2.5 MB',
            "12,50\u{00A0}€", 'November', 'Nov.', 'Montag', 'S', '1', 'For example 27/11/2026.', '',
        ]), html_entity_decode($html, ENT_QUOTES | ENT_HTML5), 'the example is in the admin language: the catalogues have only en-GB here');
    }

    public function testThemesWriteTheirPicturesWithImageAttributes(): void
    {
        $this->directory->write('core/logo.twig', '<img class="logo" {{ image_attributes(logo, {loading: "eager"}) }}>');

        self::assertSame(
            '<img class="logo" src="/branding/logo.png?v=1&amp;x=&quot;" width="240" height="60" alt="Riverside &amp; Co" loading="eager" decoding="async">',
            $this->renderer()->render($this->request, 'logo.twig', ['logo' => ['url' => '/branding/logo.png?v=1&x="', 'alt' => 'Riverside & Co', 'width' => 240, 'height' => 60]]),
        );
    }

    public function testThemesSeeWhetherTheSiteHasMoreThanOneLanguage(): void
    {
        $this->directory->write('core/languages.twig', '{{ site.multilingual ? "many" : "one" }}');

        self::assertSame('one', $this->renderer()->render($this->request, 'languages.twig'), 'no site here');
    }

    public function testUnknownStylesAndNamesFailClearly(): void
    {
        $extension = new TemplateExtension(new CurrentRequest(), new AssetUrls('/assets/', '1'), Translations::fromDirectories([]), new DateFormatter(), new Viewer('en-GB', 'UTC'));
        $failures = [];
        foreach ([
            static fn () => $extension->monthName(13),
            static fn () => $extension->weekdayName(0),
            static fn () => $extension->weekdayName(1, 'tiny'),
            static fn () => $extension->monthName(1, 'tiny'),
        ] as $call) {
            try {
                $call();
            } catch (\InvalidArgumentException $exception) {
                $failures[] = $exception->getMessage();
            }
        }

        self::assertSame([
            'Month 13 is not valid: use 1 for January … 12 for December.',
            'Weekday 0 is not valid: use 1 for Monday … 7 for Sunday.',
            'Name width "tiny" is not valid: use wide, abbreviated or narrow.',
            'Name width "tiny" is not valid: use wide, abbreviated or narrow.',
        ], $failures);
    }

    public function testResponsesAreHtml(): void
    {
        $response = $this->renderer()->response($this->request, 'page.twig', [], 404);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('site page', (string) $response->getBody());
    }

    public function testInDebugModeUnknownVariablesAreErrors(): void
    {
        $this->directory->write('core/typo.twig', '{{ titel }}');

        self::assertSame('', $this->renderer()->render($this->request, 'typo.twig'));

        $this->expectException(RuntimeError::class);
        $this->renderer(debug: true)->render($this->request, 'typo.twig');
    }

    public function testCompiledTemplatesAreCachedOutsideDebugMode(): void
    {
        $this->renderer()->render($this->request, 'page.twig');

        self::assertDirectoryExists($this->directory->path . '/cache/twig');
        self::assertSame(dirname(__DIR__, 3) . '/resources/views', TemplatePaths::core());
        self::assertSame(new \SightPress\ThemeDefault\DefaultTheme()->paths()->root, TemplatePaths::defaultTheme());
        self::assertSame(dirname(__DIR__, 3) . '/resources/assets', TemplatePaths::coreAssets());
    }

    private function renderer(bool $debug = false, bool $withFunctions = false): TemplateRenderer
    {
        $d = $this->directory->path;
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue([
            new ModuleCandidate(new FakeModule('acme', register: static function (ModuleRegistrar $r) use ($d): void {
                $r->views()->add('acme', $d . '/module');
            }), 'acme/module'),
        ])->resolve(new ModuleSelection()));
        $current = new CurrentRequest();
        $extension = new TemplateExtension(
            $current,
            new AssetUrls('/assets/', '1'),
            Translations::fromDirectories([]),
            new DateFormatter(),
            new Viewer('en-GB', 'UTC'),
            $registry,
        );
        $paths = $withFunctions
            ? new TemplatePaths([], $d)
            : new TemplatePaths([$d . '/site', $d . '/default', $d . '/missing'], $d . '/core');
        $twig = new TwigFactory()->create($paths, $registry, $extension, $d . '/cache', $debug);
        $factory = new Psr17Factory();

        return new TemplateRenderer($twig, $current, $factory, $factory);
    }
}
