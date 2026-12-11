<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\Proxy;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Proxy\ClientAddress;
use SightPress\Core\Http\Proxy\TrustedProxies;
use SightPress\Core\Tenant\TenantConfigException;

#[CoversClass(TrustedProxies::class)]
#[CoversClass(ClientAddress::class)]
#[UsesClass(TenantConfigException::class)]
final class TrustedProxiesTest extends TestCase
{
    public function testAddressesAndRangesOfBothKinds(): void
    {
        $proxies = TrustedProxies::fromConfig(['10.0.0.0/8', ' 192.0.2.10 ', '2001:db8::/32', '::1', '172.16.0.0/12', '198.51.100.0/23']);
        self::assertFalse($proxies->isEmpty());
        self::assertSame(['10.0.0.0/8', '192.0.2.10', '2001:db8::/32', '::1', '172.16.0.0/12', '198.51.100.0/23'], $proxies->listed);
        foreach (['10.1.2.3', '192.0.2.10', '2001:db8:ffff::1', '::1', '172.31.255.255', '::ffff:10.0.0.1', '198.51.101.7'] as $trusted) {
            self::assertTrue($proxies->contains($trusted), $trusted);
        }
        foreach (['11.0.0.1', '192.0.2.11', '2001:db9::1', '::2', '172.32.0.1', 'not an address', '198.51.102.1'] as $other) {
            self::assertFalse($proxies->contains($other), $other);
        }
        self::assertTrue(TrustedProxies::fromConfig(null)->isEmpty());
        self::assertTrue(TrustedProxies::fromConfig([])->isEmpty());
        self::assertFalse(TrustedProxies::none()->contains('10.0.0.1'));
        self::assertTrue(TrustedProxies::fromConfig(['0.0.0.0/0'])->contains('203.0.113.9'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function wrong(): iterable
    {
        yield 'not a list' => ['10.0.0.1', 'must be a list'];
        yield 'a map' => [['a' => '10.0.0.1'], 'must be a list'];
        yield 'not an address' => [['proxy.example.org'], '"proxy.example.org"'];
        yield 'prefix too long' => [['10.0.0.0/33'], '"10.0.0.0/33"'];
        yield 'prefix not a number' => [['10.0.0.0/x'], '"10.0.0.0/x"'];
        yield 'not text' => [[42], '"42"'];
        yield 'nested' => [[['10.0.0.1']], '"array"'];
    }

    #[DataProvider('wrong')]
    public function testAnythingElseStopsTheStart(mixed $value, string $message): void
    {
        $this->expectException(TenantConfigException::class);
        $this->expectExceptionMessage($message);

        TrustedProxies::fromConfig($value);
    }

    public function testTheClientAddressAndTheKeyRateLimitsUse(): void
    {
        self::assertSame('192.0.2.1', ClientAddress::of(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.1'])));
        self::assertSame('203.0.113.5', ClientAddress::of(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.1'])->withAttribute(ClientAddress::ATTRIBUTE, '203.0.113.5')));
        self::assertSame('unknown', ClientAddress::of(new ServerRequest('GET', '/')));
        self::assertSame('unknown', ClientAddress::of(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => 'nonsense'])));

        self::assertSame('192.0.2.1', ClientAddress::limitKey('192.0.2.1'));
        self::assertSame('192.0.2.1', ClientAddress::limitKey('::ffff:192.0.2.1'), 'IPv4 written as IPv6 is the same visitor');
        self::assertSame('2001:db8:1:2::/64', ClientAddress::limitKey('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        self::assertSame('2001:db8:1:2::/64', ClientAddress::forLimits(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '2001:db8:1:2::9'])));
        self::assertSame('unknown', ClientAddress::limitKey('unknown'));
    }
}
