<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\RateLimit;

use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Error\HttpTooManyRequestsException;
use SightPress\Core\Http\RateLimit\RateLimiters;
use SightPress\Core\Http\RateLimit\RateLimitMiddleware;
use SightPress\Core\Http\RateLimit\WindowLimiter;
use SightPress\Core\Http\Proxy\ClientAddress;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\MemoryRateLimitStore;

#[CoversClass(RateLimitMiddleware::class)]
#[CoversClass(RateLimiters::class)]
#[CoversClass(WindowLimiter::class)]
#[UsesClass(HttpTooManyRequestsException::class)]
#[UsesClass(ClientAddress::class)]
#[UsesClass(\SightPress\Core\Http\Proxy\TrustedProxies::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Clock\SystemClock::class)]
#[UsesClass(\SightPress\Core\Tenant\SiteContext::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Container\Services::class)]
#[UsesClass(\SightPress\Core\Infrastructure\Crypto\SecretBox::class)]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Tenant')]
final class RateLimitTest extends TestCase
{
    public function testStateChangingRequestsAreLimitedPerAddress(): void
    {
        $middleware = new RateLimitMiddleware(
            new RateLimiters(new MemoryRateLimitStore(), 'secret', ['write' => ['policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 minute']]),
            new FixedClock(new \DateTimeImmutable()),
        );
        $handler = new CallbackHandler(static fn () => new Response());
        $post = static fn (string $address) => new ServerRequest('POST', '/form', [], null, '1.1', ['REMOTE_ADDR' => $address]);

        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(200, $middleware->process(new ServerRequest('GET', '/'), $handler)->getStatusCode());
        }
        $middleware->process($post('192.0.2.1'), $handler);
        $middleware->process($post('192.0.2.1'), $handler);
        self::assertSame(200, $middleware->process($post('192.0.2.2'), $handler)->getStatusCode());

        try {
            $middleware->process($post('192.0.2.1'), $handler);
            self::fail('The third request was accepted.');
        } catch (HttpTooManyRequestsException $exception) {
            self::assertGreaterThanOrEqual(1, $exception->retryAfter());
            self::assertLessThanOrEqual(61, $exception->retryAfter());
        }
    }

    public function testRequestsWithoutAnAddressShareOneLimit(): void
    {
        $middleware = new RateLimitMiddleware(
            new RateLimiters(new MemoryRateLimitStore(), 'secret', ['write' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute']]),
            new FixedClock(new \DateTimeImmutable('+1 hour')),
        );
        $handler = new CallbackHandler(static fn () => new Response());
        $middleware->process(new ServerRequest('DELETE', '/x'), $handler);

        try {
            $middleware->process(new ServerRequest('PATCH', '/x'), $handler);
            self::fail('The second request was accepted.');
        } catch (HttpTooManyRequestsException $exception) {
            self::assertSame(1, $exception->retryAfter(), 'never less than one second');
        }
    }

    public function testThePartsOfALargeFileHaveTheirOwnLimit(): void
    {
        $middleware = new RateLimitMiddleware(
            new RateLimiters(new MemoryRateLimitStore(), 'secret', [
                'write' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
                'upload_part' => ['policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 minute'],
            ]),
            new FixedClock(new \DateTimeImmutable()),
        );
        $handler = new CallbackHandler(static fn () => new Response());
        $part = new ServerRequest('PATCH', '/admin/media/uploads/' . str_repeat('a', 32), [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.1']);

        $middleware->process($part, $handler);
        $middleware->process($part, $handler);
        self::assertSame(200, $middleware->process($part->withMethod('POST'), $handler)->getStatusCode(), 'parts leave the write limit alone');

        foreach ([$part, $part->withMethod('DELETE'), $part->withUri($part->getUri()->withPath('/admin/pages/1'))] as $refused) {
            try {
                $middleware->process($refused, $handler);
                self::fail('The request was accepted.');
            } catch (HttpTooManyRequestsException $exception) {
                self::assertGreaterThanOrEqual(1, $exception->retryAfter());
            }
        }
    }

    public function testTheBuiltInPolicies(): void
    {
        $limiters = new RateLimiters(new MemoryRateLimitStore(), 'secret');

        self::assertSame(5, $limiters->limiter('sign_in', 'ada@example.org')->consume(0)->getLimit());
        self::assertSame(60, $limiters->limiter('write', '192.0.2.1')->consume(0)->getLimit());
        self::assertSame(600, $limiters->limiter('upload_part', '192.0.2.1')->consume(0)->getLimit());
        self::assertSame(5, $limiters->limiter('verification_target', 'ada@example.org')->consume(0)->getLimit());
        self::assertSame(20, $limiters->limiter('verification_client', '192.0.2.1')->consume(0)->getLimit());
        self::assertSame(10, $limiters->limiter('verification_check', '192.0.2.1')->consume(0)->getLimit());
        self::assertSame(10, $limiters->limiter('verification_check_target', 'x')->consume(0)->getLimit());
        self::assertSame(10, $limiters->limiter('sign_in_account', 'x')->consume(0)->getLimit());
        self::assertSame(30, $limiters->limiter('sign_in_client', 'x')->consume(0)->getLimit());
        self::assertSame('in memory', $limiters->describe());
        self::assertSame(9, $limiters->prune(), 'the memory store forgets every count it kept');
        $sms = new RateLimiters(new MemoryRateLimitStore(), 'secret', RateLimiters::smsPolicies(['per_number' => 3, 'per_client' => 10, 'per_account' => 5, 'per_site' => 100, 'lookups_per_day' => 7]));
        self::assertSame([3, 10, 5, 100, 7], array_map(static fn (string $policy): int => $sms->limiter($policy, 'x')->consume(0)->getLimit(), ['sms_number', 'sms_client', 'sms_account', 'sms_site', 'sms_lookup']));
        self::assertSame(1, $limiters->secondsUntil(new \DateTimeImmutable('-1 hour')));
        self::assertGreaterThanOrEqual(599, $limiters->secondsUntil(new \DateTimeImmutable('+10 minutes')));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no rate limit policy "upload".');

        $limiters->limiter('upload', 'x');
    }

    public function testASiteRequestIsCountedInTheSitesOwnStore(): void
    {
        $tenant = new MemoryRateLimitStore();
        $site = new MemoryRateLimitStore();
        $policy = ['write' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute']];
        $middleware = new RateLimitMiddleware(new RateLimiters($tenant, 'secret', $policy), new FixedClock(new \DateTimeImmutable()));
        $container = new \SightPress\Core\Tests\Support\ArrayContainer([RateLimiters::class => new RateLimiters($site, 'secret', $policy)]);
        $context = new \SightPress\Core\Tenant\SiteContext(\SightPress\Core\Tests\Support\SiteFixture::site(), $container);
        $request = static fn (string $address) => new ServerRequest('POST', '/form', [], null, '1.1', ['REMOTE_ADDR' => $address])
            ->withAttribute(\SightPress\Core\Tenant\SiteContext::class, $context);
        $middleware->process($request('2001:db8:1:2::5'), new CallbackHandler(static fn () => new Response()));

        self::assertSame([], $tenant->counts);
        self::assertCount(1, $site->counts);
        try {
            $middleware->process($request('2001:db8:1:2::99'), new CallbackHandler(static fn () => new Response()));
            self::fail('Another address in the same /64 got its own limit.');
        } catch (HttpTooManyRequestsException) {
            self::assertCount(1, $site->counts);
        }
    }

    public function testOnlyWindowPoliciesWithAnIntervalAreKnown(): void
    {
        foreach ([['policy' => 'token_bucket', 'limit' => 1, 'interval' => '1 minute'], ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '0 seconds']] as $config) {
            try {
                new RateLimiters(new MemoryRateLimitStore(), 'secret', ['x' => $config])->limiter('x', 'k');
                self::fail('The policy was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('"x"', $exception->getMessage());
            }
        }
    }

    public function testTheStoreKeepsOnlyAKeyedHashOfTheKey(): void
    {
        $store = new MemoryRateLimitStore();
        new RateLimiters($store, 'secret')->limiter('sign_in', 'ada@example.org|192.0.2.1')->consume();
        $key = array_key_first($store->counts);
        self::assertSame('sign_in.' . RateLimiters::hashedKey('ada@example.org|192.0.2.1', hash_hkdf('sha256', 'secret', 32, 'sightpress rate limits')), $key);
        self::assertStringNotContainsString('ada', $key);
    }

    public function testWithoutAKeyNoCountIsKept(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Rate limits need a key');

        new RateLimiters(new MemoryRateLimitStore(), '');
    }
}
