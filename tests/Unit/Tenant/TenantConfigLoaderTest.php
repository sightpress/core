<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Tenant;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\LocaleCode;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tenant\TenantConfigException;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantAssistant::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantPolicies::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantSms::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TwoStepPolicy::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantThemes::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantRetention::class)]
#[CoversClass(TenantConfigLoader::class)]
#[UsesClass(TenantConfig::class)]
#[UsesClass(Environment::class)]
#[UsesClass(LocaleCode::class)]
#[UsesClass(\SightPress\Core\Media\MediaLimits::class)]
#[UsesClass(\SightPress\Core\Tenant\SiteMediaLimits::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantMediaLimits::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantCache::class)]
final class TenantConfigLoaderTest extends TestCase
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

    public function testItLoadsTheTenantConfigFile(): void
    {
        $this->directory->write('config/tenant.php', "<?php return ['sites_dir' => '/data/sites'];");

        $config = new TenantConfigLoader()->load($this->directory->path . '/', ['APP_ENV' => 'dev']);

        self::assertSame('/data/sites', $config->sitesDir);
        self::assertSame(Environment::Dev, $config->environment);
    }

    public function testAMissingFileIsReported(): void
    {
        $this->expectException(TenantConfigException::class);
        $this->expectExceptionMessage('The tenant configuration file is missing: ' . $this->directory->path);

        new TenantConfigLoader()->load($this->directory->path, []);
    }

    public function testTheFileMustReturnAnArray(): void
    {
        $this->directory->write('config/tenant.php', '<?php return 42;');

        $this->expectException(TenantConfigException::class);
        $this->expectExceptionMessage('config/tenant.php must return an array.');

        new TenantConfigLoader()->load($this->directory->path, []);
    }
}
