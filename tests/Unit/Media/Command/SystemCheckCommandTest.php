<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Media\Command;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\Connection;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Http\Upload\ServerLimits;
use SightPress\Core\Http\Upload\ServerLimitsCheck;
use SightPress\Core\Http\Upload\UploadProbe;
use SightPress\Core\Http\Upload\UploadProbeClient;
use SightPress\Core\Infrastructure\Clock\FrozenClock;
use SightPress\Core\Infrastructure\Crypto\SecretBox;
use SightPress\Core\Media\Command\SystemCheckCommand;
use SightPress\Core\Module\ModuleCatalogue;
use SightPress\Core\Module\ModulePolicy;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Tenant\SiteMigrator;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Media\MediaLimits;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tests\Support\ArrayCommandInput;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\RecordingOutput;
use SightPress\Core\Tests\Support\ServerLimitsFixture;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandParameter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Tenant\TenantRetention::class)]
#[CoversClass(SystemCheckCommand::class)]
#[UsesNamespace('SightPress\Core\Http\Session')]
#[UsesClass(\SightPress\Core\Tenant\RedisServer::class)]
#[UsesNamespace('SightPress\Core\Http\Upload')]
#[UsesNamespace('SightPress\Core\Media')]
#[UsesNamespace('SightPress\Core\Template')]
#[UsesClass(\SightPress\Core\Infrastructure\Clock\FrozenClock::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Crypto\SecretBox::class)]
#[UsesClass(\SightPress\Core\Tenant\Environment::class)]
#[UsesClass(\SightPress\Core\Tenant\LocaleCode::class)]
#[UsesClass(\SightPress\Core\Tenant\SiteContainerFactory::class)]
#[UsesClass(\SightPress\Core\Tenant\SiteMediaLimits::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantAssistant::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantConfig::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantMediaLimits::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantThemes::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantPolicies::class)]
#[UsesClass(\SightPress\Core\Tenant\TenantSms::class)]
#[UsesClass(\SightPress\Core\Tenant\TwoStepPolicy::class)]
#[UsesClass(\SightPress\Core\Tenant\PolicyReport::class)]
#[UsesClass(\SightPress\Core\Tenant\DomainName::class)]
#[UsesClass(\SightPress\Core\Tenant\Site::class)]
#[UsesClass(\SightPress\Core\Tenant\SiteStorage::class)]
#[UsesClass(SiteModules::class)]
#[UsesClass(SiteMigrator::class)]
#[UsesClass(ModulePolicy::class)]
#[UsesClass(ModuleCatalogue::class)]
#[UsesClass(ModuleRegistry::class)]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Http\RateLimit')]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Http\Proxy')]
#[UsesNamespace('SightPress\Core')]
final class SystemCheckCommandTest extends TestCase
{
    private ?\SightPress\Core\Privacy\Contract\ErasureKeyReport $erasures = null;

    public function testDescribesItself(): void
    {
        $command = $this->command(ServerLimitsFixture::standard());

        self::assertSame('system:check', $command->name());
        self::assertStringStartsWith('Checks the server\'s upload and input limits', $command->description());
        self::assertSame(['site', 'probe-url', 'recommend'], array_map(static fn (CommandParameter $parameter): string => $parameter->name, $command->parameters()));
    }

    public function testTheRecommendedValuesPass(): void
    {
        $output = new RecordingOutput();

        self::assertSame(Command::SUCCESS, $this->command(ServerLimitsFixture::standard())->run(new ArrayCommandInput(), $output));
        self::assertSame([
            'Upload limits',
            '  Largest file in one request: 64 MB',
            '    upload_max_filesize 64 MB, post_max_size 65 MB, web server 65 MB',
            '  Pictures: 20 MB',
            '  Videos: 64 MB (the site allows 1 GB)',
            '  Audio files: 64 MB (the site allows 200 MB)',
            '  Documents: 50 MB',
            '  memory_limit 256 MB, max_input_vars 5000, max_file_uploads 20',
            '  Folder for files being uploaded: /tmp (10 GB free)',
            'Note: The site accepts audio files up to 200 MB, but the server’s settings limit them to 64 MB. Larger ones will be possible once files can be sent in parts.',
            'Note: The site accepts videos up to 1 GB, but the server’s settings limit them to 64 MB. Larger ones will be possible once files can be sent in parts.',
            'Sessions: Sign-ins are kept in each site\'s database.',
            'Rate limits: Rate limits are counted in each site\'s database, shared by every server. Without APP_SECRET each server keeps its own key, so the counts aren\'t shared: set APP_SECRET.',
            'Proxies: No proxy is trusted: each visitor\'s address is the one the web server gives PHP.',
            'No problems found.',
        ], $output->lines);
        self::assertSame([], $output->errors);
    }

    public function testWarnsAboutARecentProxyThatIsntTrusted(): void
    {
        $cacheDir = TenantConfig::fromArray([], '/tmp/sightpress-test', [], true)->cacheDir;
        $hints = new \SightPress\Core\Http\Proxy\ProxyHints($cacheDir, new FrozenClock(new DateTimeImmutable('2026-11-23T11:00:00Z')));
        $hints->saw('203.0.113.9');
        $output = new RecordingOutput();

        try {
            self::assertSame(Command::SUCCESS, $this->command(ServerLimitsFixture::standard())->run(new ArrayCommandInput(), $output));
        } finally {
            @unlink($cacheDir . '/' . \SightPress\Core\Http\Proxy\ProxyHints::FILE);
        }
        self::assertContains('Warning: Requests came through a proxy at 203.0.113.9 (last on 2026-11-23 11:00 UTC) that isn\'t in trusted_proxies, so every visitor seemed to come from that address and shared one rate limit. If it is your load balancer or CDN, add it to trusted_proxies in config/tenant.php.', $output->lines);
    }

    public function testWarnsAboutDebugModeInProduction(): void
    {
        $output = new RecordingOutput();

        self::assertSame(Command::SUCCESS, $this->command(ServerLimitsFixture::standard(), environment: ['APP_ENV' => 'production', 'APP_DEBUG' => '1'])->run(new ArrayCommandInput(), $output));
        self::assertContains('Warning: ' . SystemCheckCommand::DEBUG_IN_PRODUCTION, $output->lines);

        foreach ([['APP_ENV' => 'production', 'APP_DEBUG' => '0'], ['APP_ENV' => 'staging', 'APP_DEBUG' => '1'], ['APP_ENV' => 'dev']] as $environment) {
            $output = new RecordingOutput();
            $this->command(ServerLimitsFixture::standard(), environment: $environment)->run(new ArrayCommandInput(), $output);
            self::assertNotContains('Warning: ' . SystemCheckCommand::DEBUG_IN_PRODUCTION, $output->lines, (string) json_encode($environment));
        }
    }

    public function testWarnsAboutAWeakAppSecretWithoutPrintingIt(): void
    {
        foreach ([str_repeat('a', 64), str_repeat('ab', 20), str_repeat('abc12', 7)] as $weak) {
            $output = new RecordingOutput();
            self::assertSame(Command::SUCCESS, $this->command(ServerLimitsFixture::standard(), environment: ['APP_SECRET' => $weak])->run(new ArrayCommandInput(), $output));
            self::assertContains('Warning: ' . SystemCheckCommand::WEAK_SECRET, $output->lines, $weak);
            self::assertStringNotContainsString($weak, implode("\n", [...$output->lines, ...$output->errors]));
        }

        foreach ([\SightPress\Core\Tests\Support\SiteFixture::SECRET, '3f9a1c7e5b2d8046af13c9e7b5d20864', 'e41b7c09d2a3f58e6b0c917d4a2e3f5081c6d7b9a0e2f4c3', 'correct-Horse-battery-staple-2026-blue'] as $strong) {
            $output = new RecordingOutput();
            $this->command(ServerLimitsFixture::standard(), environment: ['APP_SECRET' => $strong])->run(new ArrayCommandInput(), $output);
            self::assertNotContains('Warning: ' . SystemCheckCommand::WEAK_SECRET, $output->lines, $strong);
        }
    }

    public function testProblemsFailTheCheck(): void
    {
        $output = new RecordingOutput();

        self::assertSame(Command::FAILURE, $this->command(ServerLimitsFixture::phpDefaults())->run(new ArrayCommandInput(), $output));
        self::assertContains('    upload_max_filesize 2 MB, post_max_size 8 MB, web server not stated', $output->lines);
        self::assertCount(3, $output->errors);
        self::assertStringStartsWith('Files larger than 2 MB can’t be uploaded', $output->errors[0]);
        self::assertNotContains('No problems found.', $output->lines);
    }

    public function testUnlimitedAndUnknownValuesAreSaidInWords(): void
    {
        $output = new RecordingOutput();
        $this->command(ServerLimitsFixture::standard(upload: null, post: null, memory: null, proxy: null, tempFree: null))->run(new ArrayCommandInput(), $output);

        self::assertContains('  Largest file in one request: no limit', $output->lines);
        self::assertContains('  memory_limit no limit, max_input_vars 5000, max_file_uploads 20', $output->lines);
        self::assertContains('  Folder for files being uploaded: /tmp (free space unknown)', $output->lines);

        $output = new RecordingOutput();
        $this->command(ServerLimitsFixture::standard(tempWritable: false, tempFree: null))->run(new ArrayCommandInput(), $output);
        self::assertContains('  Folder for files being uploaded: /tmp (missing or not writable)', $output->lines);
    }

    public function testTheProbeConfirmsTheWebServersLimit(): void
    {
        $output = new RecordingOutput();

        $status = $this->command(ServerLimitsFixture::standard(), 65)->run(new ArrayCommandInput([], ['probe-url' => 'http://nginx']), $output);

        self::assertSame(Command::SUCCESS, $status);
        self::assertContains('Probe: the web server accepts 65 MB and refuses 66 MB.', $output->lines);
    }

    public function testTheProbeSaysWhenTheStatedLimitIsWrong(): void
    {
        $output = new RecordingOutput();

        $status = $this->command(ServerLimitsFixture::standard(), 10)->run(new ArrayCommandInput([], ['probe-url' => 'http://nginx']), $output);

        self::assertSame(Command::FAILURE, $status);
        self::assertContains('Probe: the web server accepts 10 MB and refuses 11 MB.', $output->lines);
        self::assertStringContainsString('The web server refuses requests of 11 MB, but uploads.proxy_body_limit', $output->errors[0]);
    }

    public function testTheProbeSaysWhenNothingWasRefused(): void
    {
        $output = new RecordingOutput();

        $status = $this->command(ServerLimitsFixture::standard(), 1000)->run(new ArrayCommandInput([], ['probe-url' => 'http://nginx']), $output);

        self::assertSame(Command::SUCCESS, $status);
        self::assertContains('Probe: the web server accepted every size tried, up to 66 MB.', $output->lines);
    }

    public function testARedisServerForSessionsThatDoesntAnswerIsAProblem(): void
    {
        $output = new RecordingOutput();
        $command = $this->command(ServerLimitsFixture::standard(), tenant: ['session' => ['store' => 'redis']], environment: ['SESSION_REDIS_DSN' => 'redis://127.0.0.1:1']);

        self::assertSame(Command::FAILURE, $command->run(new ArrayCommandInput(), $output));
        self::assertContains('Sessions: Sign-ins are kept in Redis at 127.0.0.1:1.', $output->lines);
        self::assertStringContainsString('could not reach the Redis server at 127.0.0.1:1', $output->errors[0]);
    }

    public function testSitesOutsideATightenedPolicyAreNotesNotProblems(): void
    {
        $output = new RecordingOutput();
        $sites = self::createStub(SiteRepository::class);
        $sites->method('all')->willReturn([\SightPress\Core\Tests\Support\SiteFixture::site('old', ['old.test'])]);

        $status = $this->command(ServerLimitsFixture::standard(), sites: $sites, tenant: ['domain_policy' => ['subdomain_of' => 'example.org']])->run(new ArrayCommandInput(), $output);

        self::assertSame(Command::SUCCESS, $status);
        self::assertContains('Note: Site "old" uses old.test, outside domain_policy (example.org and names under it). It keeps working; new domains must follow the policy.', $output->lines);
        self::assertSame('No problems found.', $output->lines[array_key_last($output->lines)]);
    }

    public function testNotesDeletedAccountsWhoseKeyIsUnknown(): void
    {
        $site = new KernelSite('system_check_erasures');
        $tenant = $site->kernel->container();
        Services::get($site->container(), Connection::class)->insert('erasure_log', ['user_id' => 7, 'email_hash' => str_repeat('a', 64), 'key_id' => '0123456789abcdef', 'erased_at' => '2026-11-01 10:00:00']);
        $this->erasures = new \SightPress\Core\Privacy\Contract\ErasureKeyReport(Services::get($tenant, SiteRepository::class), Services::get($tenant, SiteContainerFactory::class));
        $output = new RecordingOutput();

        self::assertSame(Command::SUCCESS, $this->command(ServerLimitsFixture::standard())->run(new ArrayCommandInput(), $output));
        self::assertStringContainsString('Note: Site "demo" has 1 deleted account(s) recorded with another key.', implode("\n", $output->lines));
        $site->remove();
    }

    /**
     * @param array<mixed>          $tenant
     * @param array<string, string> $environment
     */
    private function command(ServerLimits $server, int $webServerMegabytes = 65, ?SiteRepository $sites = null, array $tenant = [], array $environment = []): SystemCheckCommand
    {
        $sites ??= self::createStub(SiteRepository::class);
        $config = TenantConfig::fromArray($tenant, '/tmp/sightpress-test', $environment, true);
        $secretBox = new SecretBox(str_repeat('k', 32));
        $containers = new SiteContainerFactory(new ArrayContainer([]), $secretBox, $config);

        $modules = new SiteModules(new ModulePolicy(new ModuleCatalogue([])), new SiteMigrator($containers, new ModuleRegistry()), $containers, new FrozenClock(new DateTimeImmutable('2026-11-23T12:00:00Z')));

        return new SystemCheckCommand($server, new MediaLimits(), new ServerLimitsCheck(new MediaLimits(), $server), $sites, $containers, $config, new UploadProbeClient(new MockHttpClient(static function (string $method, string $url) use ($webServerMegabytes): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return (int) $query['bytes'] <= $webServerMegabytes * ServerLimitsFixture::MB
                ? new MockResponse('', ['http_code' => 204, 'response_headers' => [UploadProbe::ANSWER_HEADER . ': accepted']])
                : new MockResponse('', ['http_code' => 413]);
        }), new UploadProbe(str_repeat('s', 32), new FrozenClock(new DateTimeImmutable('2026-11-23T12:00:00Z')))), $modules, new \SightPress\Core\Tenant\PolicyReport($sites, $containers, $config), new \SightPress\Core\Http\Session\SessionStoreCheck($config), $this->erasures ?? new \SightPress\Core\Privacy\Contract\ErasureKeyReport($sites, $containers), new \SightPress\Core\Http\RateLimit\RateLimitStores($config, new \Psr\Log\NullLogger()), new \SightPress\Core\Http\Proxy\TrustedProxyReport($config, new \SightPress\Core\Http\Proxy\ProxyHints($config->cacheDir, new FrozenClock(new DateTimeImmutable('2026-11-23T12:00:00Z'))), new FrozenClock(new DateTimeImmutable('2026-11-23T12:00:00Z'))));
    }
}
