<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Auth;

use Closure;
use DateTimeImmutable;
use DI\Container;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use SightPress\Core\Auth\Contract\CodeStatus;
use SightPress\Core\Auth\Contract\TooManyCodes;
use SightPress\Core\Auth\Contract\VerificationChannel;
use SightPress\Core\Auth\Contract\VerificationCodes;
use SightPress\Core\Auth\Contract\VerificationPurpose;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Auth\PasswordReset;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Http\OutboundHttp;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\People\Invitations;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tests\Support\AuthFixture;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Accounts under attack (H-1.4): guessing passwords and six-digit codes on every path, through the whole kernel with
 * its real rate limits (the site's database store). Nobody gets more tries than the limits say: not one client at many
 * accounts, not a botnet (a new address for every try, IPv6 ones from one /64 counted together) at one account, and
 * no code survives its five tries or more than ten tries an hour at one address.
 */
#[CoversNothing]
final class BruteForceTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private const string PHONE = '+447400123456';

    private KernelSite $site;

    private RecordingMail $mail;

    private FixedClock $clock;

    /** @var list<string> the text of every message sent */
    private array $texts = [];

    protected function setUp(): void
    {
        $this->site = new KernelSite('brute_force', tenant: ['sms' => ['provider' => 'twilio', 'account' => 'AC' . '0123456789abcdef0123456789abcdef', 'sender' => 'SightPress']], variables: ['SMS_API_KEY' => 'canary5f2b9c1d7e4a']);
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $this->mail = new RecordingMail();
        // Five minutes into an hour, so the windows of the limits (15 minutes, an hour) start where the test expects.
        $now = new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->clock = new FixedClock($now->setTime((int) $now->format('H'), 5));
        $tenant->set(ClockInterface::class, $this->clock);
        $tenant->set(MailSender::class, $this->mail);
        $tenant->set(OutboundHttp::INNER, new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $form);
            $this->texts[] = is_string($form['Body'] ?? null) ? $form['Body'] : '';

            return new MockResponse('{"sid":"SM' . count($this->texts) . '"}', ['http_code' => 201]);
        }));
        Services::get($tenant, SiteModules::class)->turnOn($this->site->site(), 'sms', null);
        Services::get($tenant, SiteContainerFactory::class)->evict('demo');
        $this->person('max@example.org', self::PHONE);
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    /**
     * @return iterable<string, array{string, Closure(int): string}>
     */
    public static function botnets(): iterable
    {
        yield 'email, IPv4 botnet' => ['max@example.org', static fn (int $try): string => '198.51.100.' . (1 + $try)];
        yield 'mobile number, IPv6 botnet' => ['07400 123456', static fn (int $try): string => sprintf('2001:db8:%x::1', 1 + $try)];
    }

    /**
     * @param Closure(int): string $client
     */
    #[DataProvider('botnets')]
    public function testABotnetGetsTenPasswordTriesAtOneAccount(string $identifier, Closure $client): void
    {
        $answers = [];
        for ($try = 0; $try < 25; ++$try) {
            $answers[] = $this->signIn($identifier, 'wrong password ' . $try, $client($try));
        }

        self::assertSame(array_fill(0, 10, 422), array_slice($answers, 0, 10));
        self::assertSame(array_fill(0, 15, 429), array_slice($answers, 10), 'a new address for every try gains nothing');
        self::assertSame(429, $this->signIn($identifier, self::PASSWORD, $client(99)), 'not even the right password, until the limit ends');

        $this->clock->advance(16 * 60);
        self::assertSame(303, $this->signIn($identifier, self::PASSWORD, $client(100)), '15 minutes after the guessing stopped, the owner signs in');
    }

    public function testOneClientGetsThirtyTriesAcrossAccountsAndAnIpv6SlashSixtyFourIsOneClient(): void
    {
        $answers = [];
        for ($try = 0; $try < 35; ++$try) {
            // A new address inside one /64 for every try, at a new account (known or not) every time.
            $answers[] = $this->signIn('person' . $try . '@example.org', 'wrong password', sprintf('2001:db8:1:2::%x', 1 + $try));
        }

        self::assertSame(array_fill(0, 30, 422), array_slice($answers, 0, 30));
        self::assertSame(array_fill(0, 5, 429), array_slice($answers, 30));
        self::assertSame(303, $this->signIn('max@example.org', self::PASSWORD, '2001:db8:1:3::1'), 'the next /64 is someone else');
    }

    public function testFiveWrongPasswordsFromOneClientStopThatClientButNotTheOwnerElsewhere(): void
    {
        foreach (range(1, 5) as $try) {
            self::assertSame(422, $this->signIn('max@example.org', 'wrong password ' . $try, '203.0.113.7'));
        }
        self::assertSame(429, $this->signIn('max@example.org', self::PASSWORD, '203.0.113.7'));
        self::assertSame(303, $this->signIn('max@example.org', self::PASSWORD, '192.0.2.44'), 'an office on another address still signs in');
    }

    /**
     * Every path that checks a six-digit code: how to get a code to the person, and how a try looks on that path.
     *
     * @return iterable<string, array{string}>
     */
    public static function codePaths(): iterable
    {
        yield 'password reset by email' => ['reset_email'];
        yield 'password reset by text' => ['reset_text'];
        yield 'two-step confirmation' => ['two_step'];
        yield 'invitation' => ['invitation'];
        yield 'sign-up confirmation' => ['sign_up'];
        yield 'new email address' => ['email_change'];
        yield 'new mobile number' => ['phone_change'];
        yield 'first password (setup code)' => ['setup'];
    }

    #[DataProvider('codePaths')]
    public function testNoPathAllowsMoreThanFiveTriesPerCodeOrTenAnHourPerAddress(string $path): void
    {
        [$issue, $try] = $this->path($path);
        $right = $issue();
        $statuses = [];
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $statuses[] = $try(self::wrong($right), '198.51.100.' . (1 + $attempt));
        }
        self::assertSame(['wrong', 'wrong', 'wrong', 'wrong', 'locked'], $statuses);
        self::assertSame('locked', $try($right, '198.51.100.6'), 'after five wrong tries even the right code is dead');

        // A new code for the same address: six of its ten tries an hour are used, so a botnet gets four more.
        $this->clock->advance(61);
        $right = $issue();
        $statuses = [];
        for ($attempt = 0; $attempt < 6; ++$attempt) {
            $statuses[] = $try(self::wrong($right), '203.0.113.' . (1 + $attempt));
        }
        self::assertSame(['wrong', 'wrong', 'wrong', 'wrong', 'limited', 'limited'], $statuses, 'ten tries in all for the address, from any client');
        self::assertSame('limited', $try($right, '192.0.2.99'));

        $this->clock->advance(3601);
        self::assertSame('valid', $try($issue(), '192.0.2.99'), 'an hour later a new code works');
    }

    public function testOneClientGetsTenCodeTriesAcrossAddresses(): void
    {
        $codes = Services::get($this->site->container(), VerificationCodes::class);
        $statuses = [];
        for ($target = 0; $target < 12; ++$target) {
            $right = $codes->issue(VerificationPurpose::EmailVerify, VerificationChannel::Email, 'new' . $target . '@example.org')->code;
            $statuses[] = $codes->check(VerificationPurpose::EmailVerify, VerificationChannel::Email, 'new' . $target . '@example.org', self::wrong($right), sprintf('2001:db8:5:6::%x', 1 + $target))->status;
        }

        self::assertSame(array_fill(0, 10, CodeStatus::Wrong), array_slice($statuses, 0, 10));
        self::assertSame([CodeStatus::Limited, CodeStatus::Limited], array_slice($statuses, 10));
    }

    /**
     * @return array{Closure(): string, Closure(string, string): string} how to issue a code (giving its digits) and
     *                                                                   how to try one from a client
     */
    private function path(string $path): array
    {
        $container = fn () => $this->site->container();
        $codes = static fn () => Services::get($container(), VerificationCodes::class);
        $status = static fn (CodeStatus $status): string => strtolower($status->name);
        $direct = static fn (VerificationPurpose $purpose, VerificationChannel $channel, string $target): array => [
            static fn (): string => $codes()->issue($purpose, $channel, $target, 1)->code,
            static fn (string $code, string $client): string => $status($codes()->check($purpose, $channel, $target, $code, $client)->status),
        ];

        return match ($path) {
            'reset_email', 'reset_text' => [
                function () use ($path): string {
                    $target = $path === 'reset_email' ? 'max@example.org' : self::PHONE;
                    Services::get($this->site->container(), PasswordReset::class)->request(self::request('192.0.2.200'), $target);
                    if ($path === 'reset_email') {
                        $email = end($this->mail->sent);

                        return AuthFixture::codeIn($email !== false ? $email : self::fail('No email.'));
                    }
                    preg_match('/\d{3} \d{3}/', (string) end($this->texts), $match);

                    return str_replace(' ', '', $match[0] ?? self::fail('No text.'));
                },
                function (string $code, string $client) use ($path): string {
                    $reset = Services::get($this->site->container(), PasswordReset::class);
                    try {
                        return $reset->verify(self::request($client), VerificationPurpose::PasswordReset, $path === 'reset_email' ? 'max@example.org' : self::PHONE, $code) === null
                            ? $this->lastStatus(VerificationPurpose::PasswordReset, $path === 'reset_email' ? 'max@example.org' : self::PHONE)
                            : 'valid';
                    } catch (TooManyCodes) {
                        return 'limited';
                    }
                },
            ],
            'invitation' => [
                fn (): string => Services::get($this->site->container(), Invitations::class)->create('guest@example.org', 'member', null, null, null)[1]->code,
                function (string $code, string $client): string {
                    try {
                        return Services::get($this->site->container(), Invitations::class)->verify('guest@example.org', $code, $client) === null
                            ? $this->lastStatus(VerificationPurpose::Invitation, 'guest@example.org')
                            : 'valid';
                    } catch (TooManyCodes) {
                        return 'limited';
                    }
                },
            ],
            'two_step' => $direct(VerificationPurpose::StepUp, VerificationChannel::Sms, self::PHONE),
            'sign_up' => $direct(VerificationPurpose::EmailVerify, VerificationChannel::Email, 'new@example.org'),
            'email_change' => $direct(VerificationPurpose::EmailChange, VerificationChannel::Email, 'other@example.org'),
            'phone_change' => $direct(VerificationPurpose::PhoneVerify, VerificationChannel::Sms, '+447400999888'),
            default => $direct(VerificationPurpose::AccountSetup, VerificationChannel::Email, 'max@example.org'),
        };
    }

    /**
     * Why a code wasn't accepted, as the store saw it: the paths that only say "no" hide it from the visitor.
     */
    private function lastStatus(VerificationPurpose $purpose, string $target): string
    {
        $row = Services::get($this->site->container(), \Doctrine\DBAL\Connection::class)->createQueryBuilder()
            ->select('attempts')->from('verification_code')->where('purpose = :purpose')
            ->setParameter('purpose', $purpose->value)->orderBy('id', 'DESC')->setMaxResults(1)->fetchOne();
        unset($target);

        return is_numeric($row) && (int) $row >= VerificationCodes::MAX_ATTEMPTS ? 'locked' : 'wrong';
    }

    private static function wrong(string $right): string
    {
        do {
            $guess = sprintf('%06d', random_int(0, 999_999));
        } while ($guess === $right);

        return $guess;
    }

    private static function request(string $client): ServerRequest
    {
        return new ServerRequest('POST', 'http://example.org/login/forgot', [], null, '1.1', ['REMOTE_ADDR' => $client]);
    }

    private function signIn(string $identifier, string $password, string $client): int
    {
        return new Browser($this->site->kernel, 'http://example.org', $client)->submit('/login', ['email' => $identifier, 'password' => $password])->getStatusCode();
    }

    private function person(string $email, ?string $phone = null): int
    {
        $users = Services::get($this->site->container(), UserRepository::class);
        $user = new User($email, 'Max', 'Müller', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $users->save($user);
        $id = (int) $user->id();
        $roles = Services::get($this->site->container(), RoleRepository::class);
        $roles->assign($id, $roles->findRole('member') ?? throw new \LogicException('member'));
        if ($phone !== null) {
            $users->confirmPhone($id, $phone, 'mobile GB');
        }

        return $id;
    }
}
