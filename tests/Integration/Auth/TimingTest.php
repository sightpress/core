<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Auth;

use Closure;
use DateTimeImmutable;
use DI\Container;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Auth\Contract\DomainRegistration;
use SightPress\Core\Auth\Contract\SignUp;
use SightPress\Core\Auth\Contract\VerificationCodes;
use SightPress\Core\Auth\EvenTiming;
use SightPress\Core\Auth\Http\AuthPages;
use SightPress\Core\Auth\Http\ForgotPasswordHandler;
use SightPress\Core\Auth\Http\RegisterHandler;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Auth\PasswordReset;
use SightPress\Core\Auth\PasswordRules;
use SightPress\Core\Auth\Registration\RegistrationMailer;
use SightPress\Core\Auth\Registration\SelfRegistration;
use SightPress\Core\Auth\SignIn;
use SightPress\Core\Auth\SignInIdentifier;
use SightPress\Core\Auth\SignInResult;
use SightPress\Core\Http\Csrf\CsrfTokens;
use SightPress\Core\Http\Csrf\FormTokens;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Http\RateLimit\RateLimiters;
use SightPress\Core\Http\Security\CspNonce;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Http\OutboundHttp;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Rbac\Contract\RoleGrants;
use SightPress\Core\Rbac\Contract\SignUpRoles;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Core\User\Contract\UnverifiedAccounts;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Auth\Contract\EmailPolicy;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Accounts under attack (H-1.4): nobody can tell from the answer or its timing whether an address or number has an
 * account. For sign-in (email and mobile number), asking for a reset code and signing up, the known and the unknown
 * case give the same answer, and the median of 200 timed runs of each, interleaved, is within a tolerance. The site's
 * real services run on SQLite; only the password hasher is lighter (the same for both cases, so the hash still
 * dominates) and the even timing shorter than the 750 ms of production, so the test stays quick. Limits are real: the
 * clock moves on between runs so they don't refuse anyone.
 */
#[CoversNothing]
final class TimingTest extends TestCase
{
    private const int RUNS = 200;

    /**
     * The least time a reset or sign-up answer takes, in microseconds: shorter than production's 750 ms, but longer
     * than the work (about 80 ms here), as in production, so the test checks what visitors would see.
     */
    private const int EVEN = 200_000;

    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    private FixedClock $clock;

    private PasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->site = new KernelSite('timing', tenant: ['sms' => ['provider' => 'twilio', 'account' => 'AC' . '0123456789abcdef0123456789abcdef', 'sender' => 'SightPress']], variables: ['SMS_API_KEY' => 'canary5f2b9c1d7e4a']);
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $this->clock = new FixedClock(new DateTimeImmutable());
        $tenant->set(ClockInterface::class, $this->clock);
        $tenant->set(MailSender::class, new RecordingMail());
        $tenant->set(OutboundHttp::INNER, new MockHttpClient(new MockResponse('{"sid":"SM1"}', ['http_code' => 201])));
        Services::get($tenant, SiteModules::class)->turnOn($this->site->site(), 'sms', null);
        Services::get($tenant, SiteContainerFactory::class)->evict('demo');
        // Light but real argon2id: about a millisecond, for known and unknown alike.
        $this->hasher = new PasswordHasher(['memory_cost' => 1024, 'time_cost' => 2, 'threads' => 1]);

        $container = $this->site->container();
        $users = Services::get($container, UserRepository::class);
        $user = new User('max@example.org', 'Max', 'Müller', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash($this->hasher->hash(self::PASSWORD), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $users->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('member') ?? throw new \LogicException('member'));
        $users->confirmPhone((int) $user->id(), '+447400123456', 'mobile GB');
        Services::get($container, SiteSettings::class)->set(SignUp::SETTING, '1');
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function identifiers(): iterable
    {
        yield 'email address' => ['max@example.org', 'nobody@example.org'];
        yield 'mobile number' => ['07400 123456', '07400 999999'];
    }

    #[DataProvider('identifiers')]
    public function testAWrongPasswordForAKnownAccountLooksLikeAnUnknownOne(string $known, string $unknown): void
    {
        $container = $this->site->container();
        $signIn = new SignIn(
            Services::get($container, SignInIdentifier::class),
            Services::get($container, Accounts::class),
            $this->hasher,
            Services::get($container, RateLimiters::class),
            $this->clock,
            Services::get($container, Site::class),
            Services::get($container, EventDispatcherInterface::class),
        );

        $answers = $this->compare(
            fn (string $identifier, int $run): SignInResult => $signIn->attempt(self::request('POST', '/login', $run), $identifier, 'wrong password'),
            $known,
            $unknown,
        );

        self::assertEquals(SignInResult::wrongCredentials(), $answers[0]);
        self::assertEquals($answers[0], $answers[1], 'the same answer');
    }

    public function testAskingForAResetCodeLooksTheSameForAKnownAndAnUnknownAddress(): void
    {
        $container = $this->site->container();
        $handler = new ForgotPasswordHandler(
            Services::get($container, AuthPages::class),
            Services::get($container, FormValidator::class),
            Services::get($container, PasswordReset::class),
            new EvenTiming(self::EVEN),
            Services::get($container, SignInIdentifier::class),
        );

        $answers = $this->compare(
            fn (string $email, int $run): ResponseInterface => $handler->handle(self::request('POST', ForgotPasswordHandler::PATH, $run, ['email' => $email])),
            'max@example.org',
            'nobody@example.org',
        );

        self::assertSame([303, '/login/forgot/code'], [$answers[0]->getStatusCode(), $answers[0]->getHeaderLine('Location')]);
        self::assertSame([303, '/login/forgot/code'], [$answers[1]->getStatusCode(), $answers[1]->getHeaderLine('Location')]);
    }

    public function testSigningUpLooksTheSameWithAnAddressThatHasAnAccount(): void
    {
        $container = $this->site->container();
        $passwords = new PasswordRules($this->hasher, Services::get($container, SiteSettings::class));
        $registration = new SelfRegistration(
            Services::get($container, SiteSettings::class),
            Services::get($container, UnverifiedAccounts::class),
            Services::get($container, Accounts::class),
            Services::get($container, VerificationCodes::class),
            $passwords,
            Services::get($container, RegistrationMailer::class),
            Services::get($container, SignUpRoles::class),
            Services::get($container, RoleGrants::class),
            Services::get($container, EventDispatcherInterface::class),
            Services::get($container, DomainRegistration::class),
        );
        $handler = new RegisterHandler(
            Services::get($container, AuthPages::class),
            Services::get($container, FormValidator::class),
            $registration,
            $passwords,
            Services::get($container, EmailPolicy::class),
            Services::get($container, RateLimiters::class),
            new EvenTiming(self::EVEN),
            Services::get($container, Site::class),
        );
        $form = ['first_name' => 'Bea', 'last_name' => 'Kim', 'display_name' => '', 'timezone' => 'Europe/London', 'password' => 'A long and unusual passphrase 42!'];

        $answers = $this->compare(
            fn (string $email, int $run): ResponseInterface => $handler->handle(self::request('POST', RegisterHandler::PATH, $run, ['email' => $email] + $form)),
            'max@example.org',
            'new@example.org',
        );

        self::assertSame([303, $answers[0]->getHeaderLine('Location')], [$answers[1]->getStatusCode(), $answers[1]->getHeaderLine('Location')]);
        self::assertSame(303, $answers[0]->getStatusCode());
    }

    /**
     * Runs the known and the unknown case {@see RUNS} times each, interleaved, with the clock two hours on before each
     * run so no limit refuses. Asserts the medians are within 1 ms or 20 % of each other. Returns the last answer of
     * each.
     *
     * @template T
     *
     * @param Closure(string, int): T $run
     *
     * @return array{T, T}
     */
    private function compare(Closure $run, string $known, string $unknown): array
    {
        $times = [$known => [], $unknown => []];
        $answers = [];
        for ($i = 0; $i < self::RUNS * 2; ++$i) {
            // Alternate which goes first, so neither profits from a warm cache.
            $identifier = ($i % 2 === intdiv($i, 2) % 2) ? $known : $unknown;
            $this->clock->advance(7200);
            $start = hrtime(true);
            $answers[$identifier] = $run($identifier, $i);
            $times[$identifier][] = hrtime(true) - $start;
        }
        $median = static function (array $values): float {
            /** @var list<int> $values */
            sort($values);
            $middle = intdiv(count($values), 2);

            return ($values[$middle - 1] + $values[$middle]) / 2 / 1e6;
        };
        [$a, $b] = [$median($times[$known]), $median($times[$unknown])];
        self::assertCount(self::RUNS, $times[$known]);
        self::assertLessThanOrEqual(max(1.0, 0.2 * max($a, $b)), abs($a - $b), sprintf('median %.2f ms for a known account, %.2f ms for an unknown one', $a, $b));

        return [$answers[$known], $answers[$unknown]];
    }

    /**
     * A request as the middleware hands it to a handler, from a new client address each run.
     *
     * @param array<string, string> $body
     */
    private static function request(string $method, string $path, int $run, array $body = []): ServerRequestInterface
    {
        $session = new Session();
        $http = new Psr17Factory();
        $request = new ServerRequest($method, 'http://example.org' . $path, [], null, '1.1', ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', $run >> 16 & 255, $run >> 8 & 255, $run & 255)])
            ->withParsedBody($body === [] ? null : $body)
            ->withAttribute(Session::class, $session)
            ->withAttribute(CspNonce::class, new CspNonce('nonce'));

        return $request->withAttribute(CsrfTokens::class, new CsrfTokens($session, $http, new FormTokens(str_repeat('s', 40), new FixedClock(new DateTimeImmutable())), 'demo'));
    }
}
