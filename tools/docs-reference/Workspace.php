<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRegistryFormat;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfigLoader;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * A throwaway installation in a temporary folder: the kernel with every core module, and one SQLite site with every
 * optional feature on, so the reference sees what a real installation has. Nothing outside the folder is touched.
 */
final class Workspace
{
    private const string SECRET = 'docs-reference-secret-not-for-real-sites-0123456789';

    private ?ContainerInterface $site = null;

    private function __construct(private readonly string $folder, public readonly Kernel $kernel)
    {
    }

    public static function create(): self
    {
        $folder = sys_get_temp_dir() . '/sightpress-docs-reference-' . bin2hex(random_bytes(6));
        if (!mkdir($folder . '/config', 0o777, true)) {
            throw new ReferenceException(sprintf('Could not create the folder %s.', $folder));
        }
        file_put_contents($folder . '/config/tenant.php', '<?php return ' . var_export([
            'log' => ['path' => $folder . '/var/log/reference.log'],
            'session' => ['path' => $folder . '/var/sessions'],
        ], true) . ';');
        file_put_contents($folder . '/config/sites.php', '<?php return ' . var_export(['version' => SiteRegistryFormat::VERSION, 'sites' => []], true) . ';');

        $config = new TenantConfigLoader()->load($folder, ['APP_ENV' => 'production', 'APP_SECRET' => self::SECRET]);

        return new self($folder, Kernel::fromConfig($config, CoreModules::candidates()));
    }

    public function registry(): ModuleRegistry
    {
        return $this->kernel->modules();
    }

    /**
     * The services of a site made with `site:create`, so block types get what they need per site.
     */
    public function site(): ContainerInterface
    {
        if ($this->site !== null) {
            return $this->site;
        }
        $console = $this->kernel->console();
        $console->setAutoExit(false);
        $console->setCatchExceptions(false);
        $status = $console->run(new ArrayInput([
            'command' => 'site:create',
            'slug' => 'reference',
            '--domain' => 'reference.invalid',
            '--db' => 'sqlite:///' . $this->folder . '/reference.sqlite',
            '--owner-type' => 'organization',
            '--locale' => 'en-GB',
            '--admin-email' => 'reference@example.org',
            '--admin-first-name' => 'Reference',
            '--admin-last-name' => 'Writer',
            '--no-interaction' => true,
        ]), $output = new BufferedOutput());
        if ($status !== 0) {
            throw new ReferenceException('The reference site could not be created: ' . trim($output->fetch()));
        }
        $site = Services::get($this->kernel->container(), SiteRepository::class)->find('reference')
            ?? throw new ReferenceException('The reference site was not created.');

        return $this->site = Services::get($this->kernel->container(), SiteContainerFactory::class)->forSite($site);
    }

    public function remove(): void
    {
        self::delete($this->folder);
    }

    private static function delete(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            $entries = scandir($path);
            foreach ($entries === false ? [] : $entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::delete($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
