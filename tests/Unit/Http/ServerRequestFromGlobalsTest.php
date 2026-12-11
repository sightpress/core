<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\ServerRequestFromGlobals;

#[CoversClass(ServerRequestFromGlobals::class)]
final class ServerRequestFromGlobalsTest extends TestCase
{
    /** @var array<array-key, mixed> */
    private array $server = [];

    /** @var array<array-key, mixed> */
    private array $post = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->post = $_POST;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_POST = $this->post;
    }

    public function testTheAddressComesFromTheServerAndTheHostHeader(): void
    {
        $request = ServerRequestFromGlobals::create(['HTTPS' => 'on', 'SERVER_PORT' => '443', 'HTTP_HOST' => 'example.org', 'REQUEST_URI' => '/about?x=1', 'QUERY_STRING' => 'x=1'], ['Host' => 'example.org']);

        self::assertSame(['GET', 'https://example.org/about?x=1'], [$request->getMethod(), (string) $request->getUri()]);
        self::assertSame('http://localhost:8097/', (string) ServerRequestFromGlobals::create(['REQUEST_SCHEME' => 'http', 'HTTP_HOST' => 'localhost:8097', 'REQUEST_URI' => '/'])->getUri());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badHosts(): iterable
    {
        yield 'a port that doesn\'t exist' => ['example.org:99999'];
        yield 'a path' => ['evil.example/example.org'];
        yield 'user info' => ['example.org@evil.example'];
        yield 'a space' => ['example.org evil.example'];
        yield 'a line break' => ["example.org\r\nX-Spcanary: 1"];
        yield 'markup' => ['<script>example.org'];
        yield 'too long' => [str_repeat('a', 254)];
    }

    #[DataProvider('badHosts')]
    public function testAHostHeaderThatIsNotAHostGivesNoHost(string $host): void
    {
        $request = ServerRequestFromGlobals::create(['HTTP_HOST' => $host, 'SERVER_NAME' => 'example.org', 'REQUEST_URI' => '/'], ['Host' => $host]);

        self::assertSame(['', []], [$request->getUri()->getHost(), $request->getHeader('Host')]);
    }

    public function testReadsTheGlobalsAndFormsSentByPost(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'example.org', 'REQUEST_URI' => '/contact', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=utf-8'];
        $_POST = ['name' => 'Ada'];

        $request = ServerRequestFromGlobals::fromGlobals();

        self::assertSame(['POST', 'http://example.org/contact', ['name' => 'Ada']], [$request->getMethod(), (string) $request->getUri(), $request->getParsedBody()]);

        $_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'example.org', 'REQUEST_URI' => '/upload', 'CONTENT_TYPE' => 'application/json'];
        self::assertNull(ServerRequestFromGlobals::fromGlobals()->getParsedBody());
        $_SERVER = ['REQUEST_URI' => '/'];
        self::assertSame('GET', ServerRequestFromGlobals::fromGlobals()->getMethod());
    }
}
