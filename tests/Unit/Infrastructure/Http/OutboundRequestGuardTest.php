<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Http\HostResolver;
use SightPress\Core\Infrastructure\Http\OutboundAddress;
use SightPress\Core\Infrastructure\Http\OutboundHosts;
use SightPress\Core\Infrastructure\Http\OutboundHttp;
use SightPress\Core\Infrastructure\Http\OutboundRequestRefused;
use SightPress\Core\Infrastructure\Http\PublicAddress;
use SightPress\Core\Infrastructure\Http\SystemHostResolver;
use SightPress\Core\Tests\Support\Http\FixedResolver;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The SSRF guard of every outgoing request (H-1.6), with a fake resolver and a fake transport: each way of reaching a
 * private, local or cloud metadata address is refused with a clear reason before anything is sent, even when a
 * declared third party names that host, and a third party on a public address still works.
 */
#[CoversClass(OutboundHttp::class)]
#[CoversClass(OutboundAddress::class)]
#[CoversClass(OutboundRequestRefused::class)]
#[CoversClass(PublicAddress::class)]
#[UsesClass(OutboundHosts::class)]
#[UsesClass(SystemHostResolver::class)]
final class OutboundRequestGuardTest extends TestCase
{
    private const string PRIVATE = 'it is on a private or local network';

    private const string NOT_WEB = 'only web addresses (http:// or https://) with a host may be used';

    private const string CREDENTIALS = 'the address holds a user name or password';

    /**
     * Every host below is declared, as if a third party's processor named it: the guard refuses it for where it is.
     */
    private const array DECLARED = [
        'api.example.org', 'internal.example.org', 'mixed.example.org', 'v6.example.org', 'mapped.example.org',
        'nat64.example.org', 'site-local.example.org',
        'nowhere.example.org', 'localhost', 'metadata.google.internal', 'metadata.example.org',
        '10.0.0.5', '172.16.0.1', '192.168.1.1', '127.0.0.1', '0.0.0.0', '::1', '169.254.169.254', 'fd00:ec2::254',
        'fe80::1', '100.100.100.200', '224.0.0.1', 'ff02::1', '2130706433', '0x7f000001', '0177.0.0.1', '0x7f.1',
        '127.1', '0', '2852039166', '0xa9.0xfe.0xa9.0xfe', '0251.0376.0251.0376', '169.254.43518', '256.256.256.256',
        '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:a9fe:a9fe', '::ffff:0:a9fe:a9fe', '::127.0.0.1',
        '64:ff9b::a9fe:a9fe', '64:ff9b:1::1', '2002:a9fe:a9fe::1',
    ];

    private const array DNS = [
        'api.example.org' => ['93.184.215.14'],
        'localhost' => ['127.0.0.1', '::1'],
        'metadata.google.internal' => ['169.254.169.254'],
        'metadata.example.org' => ['fd00:ec2::254'],
        'internal.example.org' => ['10.1.2.3'],
        'mixed.example.org' => ['93.184.215.14', '192.168.1.10'],
        'v6.example.org' => ['::1'],
        'mapped.example.org' => ['::ffff:169.254.169.254'],
        'nat64.example.org' => ['64:ff9b::a00:1'],
        'site-local.example.org' => ['fec0::1'],
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'private 10/8' => ['https://10.0.0.5/', self::PRIVATE];
        yield 'private 172.16/12' => ['https://172.16.0.1/', self::PRIVATE];
        yield 'private 192.168/16' => ['https://192.168.1.1/', self::PRIVATE];
        yield 'loopback' => ['https://127.0.0.1/', self::PRIVATE];
        yield 'loopback by name' => ['https://localhost/', self::PRIVATE];
        yield 'this network' => ['https://0.0.0.0/', self::PRIVATE];
        yield 'IPv6 loopback' => ['https://[::1]/', self::PRIVATE];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/', self::PRIVATE];
        yield 'AWS IPv6 metadata' => ['http://[fd00:ec2::254]/latest/meta-data/', self::PRIVATE];
        yield 'Google metadata by name' => ['http://metadata.google.internal/computeMetadata/v1/', self::PRIVATE];
        yield 'Google metadata by name, with a trailing dot' => ['http://metadata.google.internal./computeMetadata/v1/', self::PRIVATE];
        yield 'Alibaba metadata (shared address space)' => ['http://100.100.100.200/latest/meta-data/', self::PRIVATE];
        yield 'IPv6 link-local' => ['https://[fe80::1]/', self::PRIVATE];
        yield 'multicast' => ['https://224.0.0.1/', self::PRIVATE];
        yield 'IPv6 multicast' => ['https://[ff02::1]/', self::PRIVATE];
        yield 'loopback as one decimal number' => ['https://2130706433/', self::PRIVATE];
        yield 'loopback as one hexadecimal number' => ['https://0x7f000001/', self::PRIVATE];
        yield 'loopback in octal' => ['https://0177.0.0.1/', self::PRIVATE];
        yield 'loopback in short hexadecimal' => ['https://0x7f.1/', self::PRIVATE];
        yield 'loopback in short form' => ['https://127.1/', self::PRIVATE];
        yield 'zero' => ['https://0/', self::PRIVATE];
        yield 'metadata as one decimal number' => ['http://2852039166/', self::PRIVATE];
        yield 'metadata in hexadecimal parts' => ['http://0xa9.0xfe.0xa9.0xfe/', self::PRIVATE];
        yield 'metadata in octal parts' => ['http://0251.0376.0251.0376/', self::PRIVATE];
        yield 'metadata in three parts' => ['http://169.254.43518/', self::PRIVATE];
        yield 'IPv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/', self::PRIVATE];
        yield 'IPv4-mapped loopback in hexadecimal' => ['https://[::ffff:7f00:1]/', self::PRIVATE];
        yield 'IPv4-mapped metadata' => ['http://[::ffff:a9fe:a9fe]/', self::PRIVATE];
        yield 'IPv4-translated metadata' => ['http://[::ffff:0:a9fe:a9fe]/', self::PRIVATE];
        yield 'IPv4-compatible loopback' => ['https://[::127.0.0.1]/', self::PRIVATE];
        yield 'NAT64 metadata' => ['http://[64:ff9b::a9fe:a9fe]/', self::PRIVATE];
        yield 'local-use NAT64' => ['https://[64:ff9b:1::1]/', self::PRIVATE];
        yield '6to4 metadata' => ['http://[2002:a9fe:a9fe::1]/', self::PRIVATE];
        yield 'a name on a private network' => ['https://internal.example.org/', self::PRIVATE];
        yield 'a name with one private address among public ones' => ['https://mixed.example.org/', self::PRIVATE];
        yield 'a name on IPv6 loopback' => ['https://v6.example.org/', self::PRIVATE];
        yield 'a name on the AWS IPv6 metadata address' => ['https://metadata.example.org/', self::PRIVATE];
        yield 'a name on an IPv4-mapped metadata address' => ['https://mapped.example.org/', self::PRIVATE];
        yield 'a name on a NAT64 address of a private one' => ['https://nat64.example.org/', self::PRIVATE];
        yield 'a name on a site-local address' => ['https://site-local.example.org/', self::PRIVATE];
        yield 'a fragment that looks like a user name' => ['https://127.0.0.1#@api.example.org/', self::PRIVATE];
        yield 'a query that looks like a user name' => ['https://127.0.0.1?@api.example.org/', self::PRIVATE];
        yield 'a name that does not resolve' => ['https://nowhere.example.org/', 'there is no server called nowhere.example.org'];
        yield 'an IPv4 form out of range' => ['https://256.256.256.256/', 'there is no server called 256.256.256.256'];
        yield 'a user name and password' => ['https://user:secret@api.example.org/', self::CREDENTIALS];
        yield 'a declared host as the user name' => ['https://api.example.org@127.0.0.1/', self::CREDENTIALS];
        yield 'two at signs' => ['https://a@api.example.org@127.0.0.1/', self::CREDENTIALS];
        yield 'an encoded slash in the user name' => ['https://127.0.0.1%2f@api.example.org/', self::CREDENTIALS];
        yield 'a backslash before an at sign' => ['https://api.example.org\\@127.0.0.1/', self::NOT_WEB];
        yield 'a backslash after the host' => ['https://127.0.0.1\\@api.example.org/', self::NOT_WEB];
        yield 'backslashes for slashes' => ['https:\\\\127.0.0.1/', self::NOT_WEB];
        yield 'one slash' => ['https:/127.0.0.1/', self::NOT_WEB];
        yield 'a tab in the host' => ["https://127.0.0.1\t/", self::NOT_WEB];
        yield 'a line break in the host' => ["https://api.example.org\r\n/", self::NOT_WEB];
        yield 'no scheme' => ['//127.0.0.1/', self::NOT_WEB];
        yield 'a relative address without a base' => ['/latest/meta-data/', self::NOT_WEB];
        yield 'a port out of range' => ['https://api.example.org:99999/', self::NOT_WEB];
        yield 'file' => ['file:///etc/passwd', self::NOT_WEB];
        yield 'gopher' => ['gopher://api.example.org:70/_', self::NOT_WEB];
        yield 'ftp' => ['ftp://api.example.org/', self::NOT_WEB];
        yield 'dict' => ['dict://127.0.0.1:6379/info', self::NOT_WEB];
        yield 'ldap' => ['ldap://api.example.org/', self::NOT_WEB];
        yield 'a PHP stream' => ['php://filter/resource=/etc/passwd', self::NOT_WEB];
        yield 'data' => ['data:text/plain,hello', self::NOT_WEB];
        yield 'phar' => ['phar:///tmp/x.phar/file', self::NOT_WEB];
        yield 'SSH' => ['https://api.example.org:22/', 'port 22 isn\'t allowed'];
        yield 'mail' => ['http://api.example.org:25/', 'port 25 isn\'t allowed'];
        yield 'Redis' => ['http://api.example.org:6379/', 'port 6379 isn\'t allowed'];
        yield 'another web port' => ['https://api.example.org:8443/', 'port 8443 isn\'t allowed'];
    }

    #[DataProvider('refused')]
    public function testEveryWayToAPrivateAddressIsRefusedBeforeAnythingIsSent(string $url, string $because): void
    {
        $http = self::guard(new MockHttpClient(static fn (): never => self::fail('Nothing may be sent.')));

        try {
            $http->request('GET', $url);
            self::fail($url . ' was sent.');
        } catch (OutboundRequestRefused $refused) {
            self::assertStringStartsWith('The request to ', $refused->getMessage());
            self::assertStringContainsString(' was refused: ' . $because, $refused->getMessage());
        }
    }

    public function testADeclaredProcessorOnAPublicAddressStillWorksAndGetsTheCheckedAddress(): void
    {
        $sent = [];
        $http = self::guard(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$url, $options['resolve'] ?? null, $options['max_redirects']];

            return new MockResponse('{"ok":true}');
        }));

        self::assertSame('{"ok":true}', $http->request('POST', 'https://api.example.org/v1/messages')->getContent());
        self::assertSame('{"ok":true}', $http->request('GET', 'http://api.example.org:443/x')->getContent());
        self::assertSame('{"ok":true}', $http->request('GET', 'https://api.example.org#@127.0.0.1/')->getContent(), 'only the fragment holds the address');
        self::assertSame('{"ok":true}', $http->request('GET', 'https://api.example.org/', ['resolve' => ['api.example.org' => '127.0.0.1']])->getContent());
        self::assertSame('{"ok":true}', $http->withOptions(['base_uri' => 'https://api.example.org/v1/'])->request('GET', 'models')->getContent());
        $pinned = ['api.example.org' => '93.184.215.14'];
        self::assertSame([
            ['https://api.example.org/v1/messages', $pinned, 0],
            ['http://api.example.org:443/x', $pinned, 0],
            ['https://api.example.org/#@127.0.0.1/', $pinned, 0],
            ['https://api.example.org/', $pinned, 0],
            ['https://api.example.org/v1/models', $pinned, 0],
        ], $sent);
    }

    public function testANameIsResolvedOnceAndTheCheckedAddressIsTheOneConnectedTo(): void
    {
        $resolver = new class () implements HostResolver {
            public int $asked = 0;

            public function addresses(string $host): array
            {
                // DNS rebinding: public for the first answer, loopback for every later one.
                return ++$this->asked === 1 ? ['93.184.215.14'] : ['127.0.0.1'];
            }
        };
        $sent = [];
        $http = new OutboundHttp(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = $options['resolve'];

            return new MockResponse('ok');
        }), OutboundHosts::of(['rebind.example.org']), $resolver);

        self::assertSame('ok', $http->request('GET', 'https://rebind.example.org/')->getContent());
        self::assertSame(1, $resolver->asked);
        self::assertSame([['rebind.example.org' => '93.184.215.14']], $sent);
        try {
            $http->request('GET', 'https://rebind.example.org/');
            self::fail('The second answer was used.');
        } catch (OutboundRequestRefused $refused) {
            self::assertStringContainsString(self::PRIVATE, $refused->getMessage());
        }
        self::assertCount(1, $sent);
    }

    public function testRedirectsAreNeverFollowed(): void
    {
        $sent = [];
        $http = self::guard(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$url, $options['max_redirects']];

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://169.254.169.254/latest/meta-data/']]);
        }));

        $response = $http->request('GET', 'https://api.example.org/', ['max_redirects' => 10]);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('http://169.254.169.254/latest/meta-data/', $response->getHeaders(false)['location'][0]);
        $response = $http->withOptions(['max_redirects' => 10])->request('GET', 'https://api.example.org/');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame([['https://api.example.org/', 0], ['https://api.example.org/', 0]], $sent);
    }

    public function testARequestMayNotChooseItsOwnProxy(): void
    {
        $http = self::guard(new MockHttpClient(static fn (): never => self::fail('Nothing may be sent.')));

        try {
            $http->request('GET', 'https://api.example.org/', ['proxy' => 'http://169.254.169.254:80']);
            self::fail('The proxy was used.');
        } catch (OutboundRequestRefused $refused) {
            self::assertSame('The request to api.example.org was refused: a request may not choose its own proxy. Whoever runs the server sets the proxy for every request.', $refused->getMessage());
        }
        $this->expectException(OutboundRequestRefused::class);
        $http->withOptions(['proxy' => 'http://127.0.0.1:3128']);
    }

    public function testTheOperatorsOwnServicesMayBeOnAPrivateNetworkButNotOnAnotherServicesPort(): void
    {
        $sent = [];
        $resolver = new class () implements HostResolver {
            public function addresses(string $host): array
            {
                throw new \LogicException('The operator\'s own services are not looked up.');
            }
        };
        $http = new OutboundHttp(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$url, $options['resolve'] ?? [], $options['max_redirects']];

            return new MockResponse('ok');
        }), OutboundHosts::of(['minio', 'ollama.internal', 'api.example.org'], ['minio', 'ollama.internal']), $resolver);

        self::assertSame('ok', $http->request('PUT', 'http://minio:9000/bucket/key')->getContent());
        self::assertSame('ok', $http->request('POST', 'http://ollama.internal:11434/v1', ['resolve' => ['ollama.internal' => '10.0.0.7'], 'max_redirects' => 3])->getContent());
        self::assertSame([['http://minio:9000/bucket/key', [], 0], ['http://ollama.internal:11434/v1', ['ollama.internal' => '10.0.0.7'], 0]], $sent);
        foreach (['http://minio:25/' => 'port 25 isn\'t allowed', 'http://minio:22/' => 'port 22 isn\'t allowed', 'http://me:secret@minio:9000/' => self::CREDENTIALS, 'gopher://minio:9000/' => self::NOT_WEB] as $url => $because) {
            try {
                $http->request('GET', $url);
                self::fail($url . ' was sent.');
            } catch (OutboundRequestRefused $refused) {
                self::assertStringContainsString($because, $refused->getMessage(), $url);
            }
        }
        self::assertCount(2, $sent);
    }

    private static function guard(MockHttpClient $transport): OutboundHttp
    {
        return new OutboundHttp($transport, OutboundHosts::of(self::DECLARED), new FixedResolver(self::DNS));
    }
}
