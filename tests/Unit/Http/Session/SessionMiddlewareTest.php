<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\Session;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Http\Session\SessionMiddleware;
use SightPress\Core\Http\Session\SessionStore;
use SightPress\Core\Tests\Support\CallbackHandler;

#[CoversClass(SessionMiddleware::class)]
#[UsesClass(Session::class)]
#[UsesClass(\SightPress\Core\Http\Session\FileSessionStore::class)]
#[UsesClass(\SightPress\Core\Tenant\SiteContext::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Crypto\SecretBox::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Container\Services::class)]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Tenant')]
final class SessionMiddlewareTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $stored = [];

    /** @var list<string> */
    private array $touched = [];

    public function testAVisitorWithoutDataGetsNoCookie(): void
    {
        $response = $this->send(new ServerRequest('GET', 'http://example.org/'), static fn (Session $s) => null);

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertFalse($response->hasHeader('Cache-Control'));
        self::assertSame([], $this->stored);
    }

    public function testStoringDataStartsTheSessionWithASafeCookie(): void
    {
        $response = $this->send(new ServerRequest('GET', 'http://example.org/'), static fn (Session $s) => $s->set('user', 7));

        $id = (string) array_key_first($this->stored);
        self::assertSame(['user' => 7], $this->stored[$id]);
        self::assertSame("sightpress_session={$id}; Path=/; HttpOnly; SameSite=Lax", $response->getHeaderLine('Set-Cookie'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testOverHttpsTheCookieIsSecureAndBoundToTheHost(): void
    {
        $response = $this->send(new ServerRequest('GET', 'https://example.org/'), static fn (Session $s) => $s->set('user', 7));

        self::assertMatchesRegularExpression(
            '/^__Host-sightpress_session=[A-Za-z0-9_-]{43}; Path=\/; HttpOnly; SameSite=Lax; Secure$/',
            $response->getHeaderLine('Set-Cookie'),
        );
    }

    public function testAKnownSessionIsLoadedAndSavedWithoutANewCookie(): void
    {
        $id = str_repeat('a', 43);
        $this->stored[$id] = ['user' => 7];
        $seen = null;

        $response = $this->send(
            $this->withCookie(new ServerRequest('GET', 'http://example.org/'), $id),
            static function (Session $s) use (&$seen): void {
                $seen = $s->get('user');
                $s->set('visits', 2);
            },
        );

        self::assertSame(7, $seen);
        self::assertSame(['user' => 7, 'visits' => 2], $this->stored[$id]);
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    public function testARequestThatChangesNothingCantUndoAnOverlappingOne(): void
    {
        $id = str_repeat('a', 43);
        $this->stored[$id] = ['_csrf' => ['old' => 'token']];

        $this->send(
            $this->withCookie(new ServerRequest('PATCH', 'http://example.org/admin/media/uploads/1'), $id),
            function (Session $s) use ($id): void {
                // The page reloads while this request runs, and stores a new form's token.
                $this->stored[$id] = ['_csrf' => ['old' => 'token', 'new' => 'token']];
            },
        );

        self::assertSame(['_csrf' => ['old' => 'token', 'new' => 'token']], $this->stored[$id]);
        self::assertSame([$id], $this->touched, 'its idle time still restarts');
    }

    public function testAPublicResponseKeepsItsCachingWhenNoCookieIsSet(): void
    {
        $id = str_repeat('a', 43);
        $this->stored[$id] = ['user' => 7];
        $request = $this->withCookie(new ServerRequest('GET', 'http://example.org/assets/css/site.css'), $id);

        $response = $this->send($request, static fn (Session $s) => null, 'public, max-age=300');

        self::assertSame('public, max-age=300', $response->getHeaderLine('Cache-Control'));
    }

    public function testAPublicResponseThatSetsANewCookieIsNotCached(): void
    {
        $response = $this->send(
            new ServerRequest('GET', 'http://example.org/'),
            static fn (Session $s) => $s->set('user', 7),
            'public, max-age=300',
        );

        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testSigningInGivesANewIdAndDeletesTheOldOne(): void
    {
        $old = str_repeat('a', 43);
        $this->stored[$old] = ['csrf' => 'x'];

        $response = $this->send(
            $this->withCookie(new ServerRequest('POST', 'http://example.org/sign-in'), $old),
            static function (Session $s): void {
                $s->regenerate();
                $s->set('user', 7);
            },
        );

        self::assertArrayNotHasKey($old, $this->stored);
        $new = (string) array_key_first($this->stored);
        self::assertSame(['csrf' => 'x', 'user' => 7], $this->stored[$new]);
        self::assertStringStartsWith("sightpress_session={$new};", $response->getHeaderLine('Set-Cookie'));
    }

    public function testSigningOutDeletesTheSessionAndTheCookie(): void
    {
        $id = str_repeat('b', 43);
        $this->stored[$id] = ['user' => 7];

        $response = $this->send(
            $this->withCookie(new ServerRequest('POST', 'https://example.org/sign-out'), $id, true),
            static fn (Session $s) => $s->invalidate(),
        );

        self::assertSame([], $this->stored);
        self::assertSame(
            '__Host-sightpress_session=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; HttpOnly; SameSite=Lax; Secure',
            $response->getHeaderLine('Set-Cookie'),
        );
    }

    public function testAnEmptiedSessionIsDeleted(): void
    {
        $id = str_repeat('c', 43);
        $this->stored[$id] = ['flash' => 'saved'];

        $response = $this->send(
            $this->withCookie(new ServerRequest('GET', 'http://example.org/'), $id),
            static fn (Session $s) => $s->remove('flash'),
        );

        self::assertSame([], $this->stored);
        self::assertStringStartsWith('sightpress_session=; Path=/; Max-Age=0;', $response->getHeaderLine('Set-Cookie'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'), 'the page showed what the session held');
    }

    public function testUnknownOrMalformedIdsStartAFreshSession(): void
    {
        foreach ([str_repeat('d', 43), 'short', '../../etc/passwd' . str_repeat('x', 27)] as $cookie) {
            $seen = 'unset';
            $this->send(
                $this->withCookie(new ServerRequest('GET', 'http://example.org/'), $cookie),
                static function (Session $s) use (&$seen): void {
                    $seen = $s->id();
                },
            );

            self::assertNull($seen, $cookie);
        }
    }

    public function testEachSiteKeepsItsSessionsInItsOwnStore(): void
    {
        $site = new \SightPress\Core\Http\Session\FileSessionStore(sys_get_temp_dir() . '/sp-session-' . bin2hex(random_bytes(4)), new \SightPress\Core\Tests\Support\FixedClock(), 120);
        $context = new \SightPress\Core\Tenant\SiteContext(
            \SightPress\Core\Tests\Support\SiteFixture::site(),
            new \SightPress\Core\Tests\Support\ArrayContainer([SessionStore::class => $site]),
        );

        $response = $this->send(
            new ServerRequest('GET', 'http://example.org/')->withAttribute(\SightPress\Core\Tenant\SiteContext::class, $context),
            static fn (Session $s) => $s->set('user', 7),
        );

        self::assertCount(0, $this->stored, 'not in the fallback store');
        $id = explode(';', substr($response->getHeaderLine('Set-Cookie'), strlen(SessionMiddleware::COOKIE . '=')))[0];
        self::assertSame(['user' => 7], $site->read($id));
        $site->delete($id);

        $this->send(
            new ServerRequest('GET', 'http://example.org/')->withAttribute(\SightPress\Core\Tenant\SiteContext::class, new \SightPress\Core\Tenant\SiteContext(
                \SightPress\Core\Tests\Support\SiteFixture::site(),
                new \SightPress\Core\Tests\Support\ArrayContainer(),
            )),
            static fn (Session $s) => $s->set('user', 8),
        );
        self::assertContains(['user' => 8], $this->stored, 'a site container without a store uses the fallback');
    }

    private function withCookie(ServerRequestInterface $request, string $id, bool $secure = false): ServerRequestInterface
    {
        return $request->withCookieParams([$secure ? SessionMiddleware::SECURE_COOKIE : SessionMiddleware::COOKIE => $id]);
    }

    /**
     * @param \Closure(Session): mixed $use
     */
    private function send(ServerRequestInterface $request, \Closure $use, ?string $cacheControl = null): ResponseInterface
    {
        $stored = &$this->stored;
        $touched = &$this->touched;
        $store = new class ($stored, $touched) implements SessionStore {
            /**
             * @param array<string, array<string, mixed>> $stored
             * @param list<string>                        $touched
             */
            public function __construct(private array &$stored, private array &$touched)
            {
            }

            public function read(string $id): ?array
            {
                return $this->stored[$id] ?? null;
            }

            public function write(string $id, array $data): void
            {
                $this->stored[$id] = $data;
            }

            public function touch(string $id): void
            {
                $this->touched = [...$this->touched, $id];
            }

            public function delete(string $id): void
            {
                unset($this->stored[$id]);
            }
        };

        return new SessionMiddleware($store)->process($request, new CallbackHandler(
            static function (ServerRequestInterface $request) use ($use, $cacheControl): ResponseInterface {
                $use(Session::fromRequest($request));

                return $cacheControl === null ? new Response() : new Response(200, ['Cache-Control' => $cacheControl]);
            },
        ));
    }
}
