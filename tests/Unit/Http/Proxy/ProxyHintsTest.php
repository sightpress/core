<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\Proxy;

use DateTimeImmutable;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Proxy\ProxyHints;
use SightPress\Core\Http\Proxy\TrustedProxies;
use SightPress\Core\Http\Proxy\TrustedProxyReport;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tests\Support\FixedClock;

#[CoversClass(ProxyHints::class)]
#[CoversClass(TrustedProxyReport::class)]
#[UsesClass(TrustedProxies::class)]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Tenant')]
#[UsesClass(\SightPress\Core\Media\MediaLimits::class)]
final class ProxyHintsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sp-hints-' . bin2hex(random_bytes(6)) . '/cache';
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/' . ProxyHints::FILE);
        @rmdir($this->dir);
        @rmdir(dirname($this->dir));
    }

    public function testASightingIsWrittenAtMostEveryTenMinutes(): void
    {
        $clock = new FixedClock(new DateTimeImmutable('2026-12-08 10:00:00 UTC'));
        $hints = new ProxyHints($this->dir, $clock);
        self::assertNull($hints->latest());
        $hints->saw('10.0.0.7');
        self::assertSame('2026-12-08 10:00', ($hints->latest() ?? self::fail('nothing seen'))['seen_at']->format('Y-m-d H:i'));
        $clock->advance(300);
        $hints->saw('10.0.0.7');
        self::assertSame('2026-12-08 10:00', ($hints->latest() ?? self::fail('nothing seen'))['seen_at']->format('Y-m-d H:i'), 'not again so soon');
        $hints->saw('10.0.0.8');
        self::assertSame('10.0.0.8', ($hints->latest() ?? self::fail('nothing seen'))['address'], 'another proxy is written at once');
        $clock->advance(600);
        $hints->saw('10.0.0.8');
        self::assertSame('2026-12-08 10:15', ($hints->latest() ?? self::fail('nothing seen'))['seen_at']->format('Y-m-d H:i'));
        file_put_contents($this->dir . '/' . ProxyHints::FILE, '{"address": 1}');
        self::assertNull($hints->latest(), 'a damaged file is nothing');
    }

    public function testSystemCheckWarnsAboutARecentProxyThatIsntListed(): void
    {
        $clock = new FixedClock(new DateTimeImmutable('2026-12-08 10:00:00 UTC'));
        $hints = new ProxyHints($this->dir, $clock);
        $none = new TrustedProxyReport($this->config([]), $hints, $clock);
        self::assertSame('No proxy is trusted: each visitor\'s address is the one the web server gives PHP.', $none->describe());
        self::assertSame([], $none->warnings(), 'nothing seen');

        $hints->saw('10.0.0.7');
        self::assertSame(['Requests came through a proxy at 10.0.0.7 (last on 2026-12-08 10:00 UTC) that isn\'t in trusted_proxies, so every visitor seemed to come from that address and shared one rate limit. If it is your load balancer or CDN, add it to trusted_proxies in config/tenant.php.'], $none->warnings());

        $listed = new TrustedProxyReport($this->config(['10.0.0.0/8', '192.0.2.1']), $hints, $clock);
        self::assertSame('Forwarding headers are believed only from 10.0.0.0/8, 192.0.2.1.', $listed->describe());
        self::assertSame([], $listed->warnings(), 'listed since');

        $clock->advance(TrustedProxyReport::RECENT + 1);
        self::assertSame([], $none->warnings(), 'too long ago');
    }

    /**
     * @param list<string> $proxies
     */
    private function config(array $proxies): TenantConfig
    {
        return new TenantConfig('/p', Environment::Test, false, '/p/r.php', '/p/sites', '/p/cache', '/p/log', Level::Notice, trustedProxies: $proxies === [] ? null : TrustedProxies::fromConfig($proxies));
    }
}
