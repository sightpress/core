<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\Proxy;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Http\Proxy\ClientAddress;
use SightPress\Core\Http\Proxy\ProxyHints;
use SightPress\Core\Http\Proxy\TrustedProxies;
use SightPress\Core\Http\Proxy\TrustedProxyMiddleware;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Core\Tests\Support\FixedClock;

#[CoversClass(TrustedProxyMiddleware::class)]
#[UsesClass(TrustedProxies::class)]
#[UsesClass(ClientAddress::class)]
#[UsesClass(ProxyHints::class)]
final class TrustedProxyMiddlewareTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sp-proxy-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/' . ProxyHints::FILE);
        @rmdir($this->dir);
    }

    public function testFromAnUntrustedAddressTheHeadersAreIgnored(): void
    {
        $seen = $this->pass(['10.0.0.0/8'], 'http://example.org/', '8.8.4.4', [
            'X-Forwarded-For' => '198.51.100.1',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'evil.example',
        ], ['HTTPS' => 'off']);
        self::assertSame('8.8.4.4', ClientAddress::of($seen));
        self::assertSame('http://example.org/', (string) $seen->getUri(), 'not even the scheme PHP built from X-Forwarded-Proto');
        self::assertNull(new ProxyHints($this->dir, new FixedClock())->latest(), 'a public address is a visitor, not a proxy');

        $https = $this->pass([], 'http://example.org:443/', '203.0.113.9', ['X-Forwarded-Proto' => 'http'], ['HTTPS' => 'on']);
        self::assertSame('https://example.org/', (string) $https->getUri(), 'the web server says HTTPS');
        $scheme = $this->pass([], 'http://example.org/', '203.0.113.9', ['X-Forwarded-Proto' => 'https'], ['REQUEST_SCHEME' => 'https']);
        self::assertSame('https', $scheme->getUri()->getScheme());
        $same = $this->pass([], 'http://example.org/', '203.0.113.9', ['X-Forwarded-Proto' => 'https']);
        self::assertSame('http://example.org/', (string) $same->getUri());

        $plain = $this->pass([], 'https://example.org/', '203.0.113.9');
        self::assertSame('https://example.org/', (string) $plain->getUri(), 'no headers: nothing changes');
        self::assertSame('unknown', ClientAddress::of($this->pass([], 'https://example.org/', null)));
    }

    public function testAProxyThatIsntListedIsNotedForSystemCheck(): void
    {
        $this->pass(['192.0.2.1'], 'http://example.org/', '10.0.0.7', ['X-Forwarded-For' => '198.51.100.1']);
        $seen = new ProxyHints($this->dir, new FixedClock())->latest();
        self::assertSame('10.0.0.7', $seen['address'] ?? null);
    }

    public function testBehindATrustedProxyTheVisitorAndHowTheyCameAreBelieved(): void
    {
        $seen = $this->pass(['10.0.0.0/8'], 'http://app.internal:8080/page?x=1', '10.0.0.2', [
            'X-Forwarded-For' => '1.2.3.4, 198.51.100.1, 10.0.0.9',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'Example.org',
        ]);
        self::assertSame('198.51.100.1', ClientAddress::of($seen), 'from the right, the first that is no proxy: what the visitor added is ignored');
        self::assertSame('https://example.org/page?x=1', (string) $seen->getUri());
        self::assertSame('example.org', $seen->getHeaderLine('Host'));

        $port = $this->pass(['10.0.0.0/8'], 'http://app.internal/', '10.0.0.2', ['X-Forwarded-For' => '198.51.100.1', 'X-Forwarded-Host' => 'example.org:8443', 'X-Forwarded-Proto' => 'https']);
        self::assertSame('https://example.org:8443/', (string) $port->getUri());
        self::assertSame('example.org:8443', $port->getHeaderLine('Host'));

        $allProxies = $this->pass(['10.0.0.0/8'], 'http://example.org/', '10.0.0.2', ['X-Forwarded-For' => '10.0.0.5, 10.0.0.6']);
        self::assertSame('10.0.0.5', ClientAddress::of($allProxies), 'every hop a proxy: the leftmost');

        $junk = $this->pass(['10.0.0.0/8'], 'http://example.org/', '10.0.0.2', ['X-Forwarded-For' => 'nonsense, 10.0.0.6', 'X-Forwarded-Proto' => 'gopher', 'X-Forwarded-Host' => 'bad host/']);
        self::assertSame('10.0.0.6', ClientAddress::of($junk), 'an entry that is no address: the nearest proxy');
        self::assertSame('http://example.org/', (string) $junk->getUri(), 'and an unknown scheme or a broken host changes nothing');

        $hostOnly = $this->pass(['10.0.0.0/8'], 'http://example.org/', '10.0.0.2', ['X-Forwarded-Host' => 'www.example.org']);
        self::assertSame('10.0.0.2', ClientAddress::of($hostOnly));
        self::assertSame('www.example.org', $hostOnly->getUri()->getHost());
    }

    public function testTheStandardForwardedHeaderComesFirst(): void
    {
        $seen = $this->pass(['10.0.0.0/8', '2001:db8::/32'], 'http://app.internal/', '10.0.0.2', [
            'Forwarded' => 'for=192.0.2.43;proto=http, for="[2001:db8:cafe::17]:4711";proto=https;host="example.org", for=10.0.0.3:80;proto=http',
            'X-Forwarded-For' => '203.0.113.1',
        ]);
        // 2001:db8:cafe::17 is in a trusted range, so the visitor is 192.0.2.43, the first hop with its own proto.
        self::assertSame('192.0.2.43', ClientAddress::of($seen));
        self::assertSame('http', $seen->getUri()->getScheme());
        self::assertSame('example.org', $seen->getUri()->getHost(), 'the only host given');

        $unknown = $this->pass(['10.0.0.0/8'], 'http://app.internal/', '10.0.0.2', ['Forwarded' => 'for=unknown, for=198.51.100.7;proto=HTTPS;by=10.0.0.2']);
        self::assertSame('198.51.100.7', ClientAddress::of($unknown));
        self::assertSame('https', $unknown->getUri()->getScheme());
        self::assertSame('app.internal', $unknown->getUri()->getHost());

        $ipv6 = $this->pass(['10.0.0.0/8'], 'http://app.internal/', '10.0.0.2', ['Forwarded' => 'for="[2001:db8::5]"']);
        self::assertSame('2001:db8::5', ClientAddress::of($ipv6));
    }

    /**
     * @param list<string>          $trusted
     * @param array<string, string> $headers
     * @param array<string, string> $server
     */
    private function pass(array $trusted, string $uri, ?string $remote, array $headers = [], array $server = []): ServerRequestInterface
    {
        $seen = null;
        $middleware = new TrustedProxyMiddleware(TrustedProxies::fromConfig($trusted), new ProxyHints($this->dir, new FixedClock()));
        $middleware->process(
            new ServerRequest('GET', $uri, $headers, null, '1.1', ($remote === null ? [] : ['REMOTE_ADDR' => $remote]) + $server),
            new CallbackHandler(static function (ServerRequestInterface $request) use (&$seen): Response {
                $seen = $request;

                return new Response();
            }),
        );
        self::assertInstanceOf(ServerRequestInterface::class, $seen);

        return $seen;
    }
}
