<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Http\OutboundAddress;
use SightPress\Core\Infrastructure\Http\OutboundRequestRefused;
use SightPress\Core\Template\Message;

#[CoversClass(OutboundAddress::class)]
#[UsesClass(OutboundRequestRefused::class)]
#[UsesClass(Message::class)]
final class OutboundAddressTest extends TestCase
{
    public function testReadsTheHostAndPortTheClientConnectsTo(): void
    {
        $address = OutboundAddress::of('https://User:pw@API.Example.org:8443/v1?q=1', null);
        self::assertSame(['https', 'api.example.org', 8443, true], [$address->scheme, $address->host, $address->port, $address->credentials]);

        $relative = OutboundAddress::of('/v1/messages', 'http://[::1]/');
        self::assertSame(['http', '::1', 80, false], [$relative->scheme, $relative->host, $relative->port, $relative->credentials]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notWebAddresses(): iterable
    {
        yield 'another scheme' => ['ftp://example.org/'];
        yield 'no host' => ['https://'];
        yield 'an empty host' => ['http:///x'];
        yield 'no scheme' => ['//example.org/'];
        yield 'brackets around a name' => ['http://[zz]/'];
    }

    #[DataProvider('notWebAddresses')]
    public function testRefusesWhatIsNotAWebAddressWithAHost(string $url): void
    {
        $this->expectException(OutboundRequestRefused::class);
        OutboundAddress::of($url, null);
    }
}
