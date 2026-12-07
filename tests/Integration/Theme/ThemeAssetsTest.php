<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Theme;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Template\AssetUrls;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestProject;

/**
 * The default theme's files through the whole kernel: `/assets/…` on a site's host, with caching headers that
 * survive the security and session middleware.
 */
#[CoversNothing]
final class ThemeAssetsTest extends TestCase
{
    private TestProject $project;

    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->project = new TestProject();
        $this->project->directory->write('config/sites.php', '<?php return ' . var_export([
            'version' => 2,
            'sites' => ['demo' => SiteFixture::entry('demo', [
                'domains' => ['example.org'],
                'db_dsn' => SiteFixture::secretBox()->encrypt('sqlite:///:memory:'),
            ])],
        ], true) . ';');
        $this->kernel = Kernel::fromConfig(
            new TenantConfigLoader()->load($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]),
            CoreModules::candidates(),
        );
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testTheStylesheetIsServedAndCachedForAYearWhenVersioned(): void
    {
        $url = $this->assetUrl('css/site.css');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $response = $this->kernel->handle(new ServerRequest('GET', 'http://example.org' . $url)->withQueryParams($query));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('.skip-link', (string) $response->getBody());
        self::assertNotSame('', $response->getHeaderLine('ETag'));
    }

    public function testTheAdminPanelsAndCoresOwnFilesAreVersionedTheSameWay(): void
    {
        foreach (['admin/css/admin.css', 'admin/js/site.js', 'js/code.js', 'js/embed.js'] as $path) {
            $url = $this->assetUrl($path);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertArrayHasKey('v', $query, $path);
            $response = $this->kernel->handle(new ServerRequest('GET', 'http://example.org' . $url)->withQueryParams($query));
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'), $path);
        }
    }

    public function testAnAddressWithAnotherVersionIsCachedBriefly(): void
    {
        $response = $this->kernel->handle(new ServerRequest('GET', 'http://example.org/assets/css/site.css?v=1')->withQueryParams(['v' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('public, max-age=300', $response->getHeaderLine('Cache-Control'));
    }

    public function testTheTokensBecomeCustomPropertiesForEveryMode(): void
    {
        $css = (string) $this->kernel->handle(new ServerRequest('GET', 'http://example.org/assets/tokens.css'))->getBody();

        self::assertStringContainsString('--color-background: #ffffff;', $css);
        self::assertStringContainsString('--font-size-base: 1.125rem;', $css);
        self::assertStringContainsString('@media (prefers-color-scheme: dark)', $css);
        self::assertStringContainsString('@media (prefers-contrast: more) and (prefers-color-scheme: dark)', $css);
    }

    public function testARevalidationAnswersNotModified(): void
    {
        $first = $this->kernel->handle(new ServerRequest('GET', 'http://example.org/assets/js/site.js'));
        $again = $this->kernel->handle(
            new ServerRequest('GET', 'http://example.org/assets/js/site.js')->withHeader('If-None-Match', $first->getHeaderLine('ETag')),
        );

        self::assertSame(304, $again->getStatusCode());
    }

    public function testTheThemeManifestAndTemplatesAreNotServed(): void
    {
        foreach (['/assets/../theme.json', '/assets/../templates/master.html.twig', '/assets/css/missing.css'] as $path) {
            self::assertSame(404, $this->kernel->handle(new ServerRequest('GET', 'http://example.org' . $path))->getStatusCode(), $path);
        }
    }

    private function assetUrl(string $path): string
    {
        $site = Services::get($this->kernel->container(), SiteRepository::class)->find('demo');
        self::assertInstanceOf(Site::class, $site);

        return Services::get(Services::get($this->kernel->container(), SiteContainerFactory::class)->forSite($site), AssetUrls::class)->url($path);
    }
}
