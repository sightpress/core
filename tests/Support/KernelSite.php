<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use DI\Container;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Http\HostResolver;
use SightPress\Core\Infrastructure\Migration\MigrationConfigurationFactory;
use SightPress\Core\Kernel;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Rbac\RbacSeeder;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\Http\FixedResolver;

/**
 * A tenant project with one site (`demo` on `example.org`) booted through the whole kernel, its database on a SQLite
 * file (or the DB matrix server), migrated and seeded. Files go to the project's `sites/` folder.
 */
final class KernelSite
{
    public readonly TestProject $project;

    public readonly Kernel $kernel;

    /**
     * @param list<string> $domains
     * @param list<string>          $locales      the first one is the default
     * @param list<ModuleCandidate> $extraModules modules installed next to core's
     * @param array<string, mixed>  $tenant       extra tenant settings
     * @param array<string, string> $variables    extra environment variables
     * @param array<string, string> $otherSites   other sites of the same tenant (slug → domain), migrated and seeded too
     * @param array<string, mixed>  $demo         registry settings of the demo site to change, such as `storage`
     */
    public function __construct(string $name, array $domains = ['example.org'], string $environment = 'test', array $locales = ['en-GB'], array $extraModules = [], array $tenant = [], array $variables = [], array $otherSites = [], array $demo = [])
    {
        $this->project = new TestProject($tenant);
        $sites = [];
        foreach (['demo' => $domains] + array_map(static fn (string $domain): array => [$domain], $otherSites) as $slug => $hosts) {
            $sites[$slug] = SiteFixture::entry($slug, [
                'domains' => $hosts,
                'default_locale' => $locales[0],
                'locales' => $locales,
                'db_dsn' => SiteFixture::secretBox()->encrypt(TestDatabases::dsn($slug === 'demo' ? $name : $name . '_' . $slug, $this->project->path())),
            ] + ($slug === 'demo' ? $demo : []));
        }
        $this->project->directory->write('config/sites.php', '<?php return ' . var_export([
            'version' => \SightPress\Core\Tenant\SiteRegistryFormat::VERSION,
            'sites' => $sites,
        ], true) . ';');
        $this->kernel = Kernel::fromConfig(
            new TenantConfigLoader()->load($this->project->path(), ['APP_ENV' => $environment, 'APP_SECRET' => SiteFixture::SECRET] + $variables),
            [...CoreModules::candidates(), ...$extraModules],
        );
        // Tests never ask DNS: every name a third party's request goes to is on a public address.
        $tenant = $this->kernel->container();
        if ($tenant instanceof Container) {
            $tenant->set(HostResolver::class, new FixedResolver(others: [FixedResolver::PUBLIC]));
        }

        foreach (array_keys($sites) as $slug) {
            $this->prepare($slug);
        }
    }

    private function prepare(string $slug): void
    {
        $container = $this->container($slug);
        $dependencies = DependencyFactory::fromConnection(
            new ExistingConfiguration(new MigrationConfigurationFactory()->create($this->kernel->modules())),
            new ExistingConnection(Services::get($container, Connection::class)),
        );
        $dependencies->getMetadataStorage()->ensureInitialized();
        $dependencies->getMigrator()->migrate(
            $dependencies->getMigrationPlanCalculator()->getPlanUntilVersion(
                $dependencies->getVersionAliasResolver()->resolveVersionAlias('latest'),
            ),
            new MigratorConfiguration(),
        );
        Services::get($container, RbacSeeder::class)->seed();
        // As site:create does, the site stores a choice for each external module it was made with: its default.
        $policy = Services::get($this->kernel->container(), \SightPress\Core\Module\ModulePolicy::class);
        foreach ($policy->optional() as $module) {
            if ($module->external) {
                Services::get($container, \SightPress\Core\Module\SiteModuleStore::class)->save($module->id(), $policy->defaultFor($module->id()), new \DateTimeImmutable(), null);
            }
        }
        Services::get($this->kernel->container(), SiteContainerFactory::class)->evict($slug);
    }

    public function site(string $slug = 'demo'): Site
    {
        $site = Services::get($this->kernel->container(), SiteRepository::class)->find($slug);
        \assert($site !== null);

        return $site;
    }

    /**
     * A site's container (the demo site's unless another is named).
     */
    public function container(string $slug = 'demo'): ContainerInterface
    {
        return Services::get($this->kernel->container(), SiteContainerFactory::class)->forSite($this->site($slug));
    }

    /**
     * Forgets every rate-limit count of a site, so a test class that sends far more than a person would in a minute
     * (one site per class, many cases) isn't answered 429 instead. Rate limits are counted in the site's database
     * (ADR-0102), and the cache folder only before that.
     */
    public function forgetRateLimits(string $slug = 'demo'): void
    {
        $connection = Services::get($this->container($slug), Connection::class);
        if ($connection->createSchemaManager()->tablesExist(['rate_limit'])) {
            $connection->createQueryBuilder()->delete('rate_limit')->executeStatement();
        }
    }

    public function remove(): void
    {
        $this->project->remove();
    }
}
