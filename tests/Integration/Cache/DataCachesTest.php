<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Cache;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Menu\Contract\MenuName;
use SightPress\Core\Menu\MenuEditor;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\Queries\QueryCounter;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;

/**
 * H-2.3: settings, menus, the site profile and which features are on are read from the read cache on a warm
 * request, and a change made on one app server is what the next request on another one reads (the `database`
 * store shares what was purged).
 */
#[CoversNothing]
final class DataCachesTest extends TestCase
{
    private KernelSite $site;

    private ?TemporaryDirectory $other = null;

    protected function setUp(): void
    {
        $this->site = new KernelSite('data_caches');
        $editor = Services::get($this->site->container(), PageEditor::class);
        $now = new DateTimeImmutable();
        $editor->create('en-GB', new PageContent('Home', 'home', 'Welcome.'))->changeState(PageState::Published, $now);
        $about = $editor->create('en-GB', new PageContent('About us', 'about', 'Who we are.'));
        $about->changeState(PageState::Published, $now);
        Services::get($this->site->container(), PageRepository::class)->flush();
        Services::get($this->site->container(), MenuEditor::class)->add(MenuName::Main, (int) $about->id(), 'About us');
    }

    protected function tearDown(): void
    {
        $this->other?->remove();
        $this->site->remove();
    }

    public function testAWarmRequestReadsNoSettingsMenusOrFeatureChoices(): void
    {
        // The very first page a site shows makes its default branding files once, which changes a setting.
        $this->render($this->site->kernel, '/about');
        $this->fresh($this->site->kernel);
        $this->render($this->site->kernel, '/about');
        $counter = $this->fresh($this->site->kernel);

        $this->render($this->site->kernel, '/about');

        $read = implode("\n", $counter->queries());
        foreach (['site_settings', 'menu_items', 'site_module'] as $table) {
            self::assertStringNotContainsString($table, $read, $table . ' is read from the cache');
        }
    }

    public function testAChangedSettingIsWhatTheNextRequestOnAnotherServerReads(): void
    {
        $second = $this->secondServer();
        self::assertStringContainsString('Demo', $this->render($this->site->kernel, '/about'));
        self::assertStringContainsString('Demo', $this->render($second, '/about'));

        Services::get($this->site->container(), SiteSettings::class)->set(SiteProfile::NAME, 'Riverside Library');
        $this->fresh($second);

        self::assertStringContainsString('Riverside Library', $this->render($second, '/about'));
        self::assertStringContainsString('Riverside Library', $this->visit($second, '/about'), 'and its page cache too');
    }

    /**
     * A second app server: the same project and database, its own cache folder (so its own copies of cached pages).
     */
    private function secondServer(): Kernel
    {
        $this->other = new TemporaryDirectory();
        $project = $this->site->project->path();
        $tenant = require $project . '/config/tenant.php';
        \assert(is_array($tenant));
        $this->other->write('config/tenant.php', '<?php return ' . var_export(['cache_dir' => $this->other->path . '/var/cache', 'registry' => ['path' => $project . '/config/sites.php'], 'sites_dir' => $project . '/sites'] + $tenant, true) . ';');

        return Kernel::fromConfig(
            new TenantConfigLoader()->load($this->other->path, ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]),
            CoreModules::candidates(),
        );
    }

    /**
     * The next request as PHP-FPM serves it: nothing kept in memory; returns a counter of its queries.
     */
    private function fresh(Kernel $kernel): QueryCounter
    {
        Services::get($kernel->container(), SiteContainerFactory::class)->evict('demo');
        Services::get($kernel->container(), CachePools::class)->reset();
        $factory = Services::get($kernel->container(), SiteContainerFactory::class);

        return QueryCounter::attach($factory->forSite($this->site->site()));
    }

    /**
     * The page made fresh (a cookie of SightPress's own keeps the page cache out of the way).
     */
    private function render(Kernel $kernel, string $path): string
    {
        $browser = new Browser($kernel, 'https://example.org');
        $browser->cookies['sightpress_test'] = '1';

        return (string) $browser->request('GET', $path)->getBody();
    }

    private function visit(Kernel $kernel, string $path): string
    {
        return (string) new Browser($kernel, 'https://example.org')->request('GET', $path)->getBody();
    }
}
