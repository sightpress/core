<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Sms;

use DateTimeImmutable;
use DI\Container;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Http\OutboundHttp;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Infrastructure\Sms\TextMessages;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Sms\Contract\SmsRefused;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Sms\PhoneNumber;
use SightPress\Module\Sms\SmsFailure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Accounts under attack (H-1.4), text messages at the site's cost (SMS pumping): codes to many numbers, resends to one
 * number, premium-rate and other numbers that aren't mobile, and the per-site daily cap, which stops every send until
 * the next day and tells the site's admins once. Through the site's real services with a pretend Twilio.
 */
#[CoversNothing]
final class SmsCostAbuseTest extends TestCase
{
    private KernelSite $site;

    private RecordingMail $mail;

    private FixedClock $clock;

    /** @var list<string> numbers the provider was asked to text */
    private array $sent = [];

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testOneClientCantSendCodesToManyNumbers(): void
    {
        $this->boot();
        $refused = [];
        for ($number = 0; $number < 14; ++$number) {
            $refused[] = $this->code(sprintf('+4474009000%02d', $number), null, '198.51.100.7');
        }

        self::assertSame(array_fill(0, 10, null), array_slice($refused, 0, 10), '10 codes an hour from one client');
        self::assertSame(array_fill(0, 4, SmsFailure::RateLimited), array_slice($refused, 10));
        self::assertCount(10, $this->sent);

        $refused = [];
        for ($number = 0; $number < 11; ++$number) {
            $refused[] = $this->code(sprintf('+4474009100%02d', $number), null, sprintf('2001:db8:7:8::%x', 1 + $number));
        }
        self::assertSame([...array_fill(0, 10, null), SmsFailure::RateLimited], $refused, 'a new address in the same /64 is the same client');
    }

    public function testOneAccountAndOneNumberGetOnlyAFewCodes(): void
    {
        $this->boot();
        $resends = [];
        for ($try = 0; $try < 5; ++$try) {
            $resends[] = $this->code('+447400123456', null, '203.0.113.' . (1 + $try));
        }
        self::assertSame([null, null, null, SmsFailure::RateLimited, SmsFailure::RateLimited], $resends, 'three codes an hour to one number, from any client');

        $account = [];
        for ($try = 0; $try < 7; ++$try) {
            $account[] = $this->code(sprintf('+4474005550%02d', $try), 42, '192.0.2.' . (1 + $try));
        }
        self::assertSame([null, null, null, null, null, SmsFailure::RateLimited, SmsFailure::RateLimited], $account, 'five codes an hour for one account, to any number');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notMobile(): iterable
    {
        yield 'premium rate' => ['+449098790000'];
        yield 'shared cost' => ['+448456460000'];
        yield 'landline' => ['+442079460000'];
        yield 'personal number' => ['+447011234567'];
        yield 'another country' => ['+15005550006'];
    }

    #[DataProvider('notMobile')]
    public function testNumbersThatArentMobileInTheSitesCountriesAreRefusedBeforeAnythingIsSent(string $number): void
    {
        $this->boot();

        self::assertContains($this->code($number, null, '192.0.2.1'), [SmsFailure::InvalidNumber, SmsFailure::UnsupportedCountry]);
        self::assertSame([], $this->sent, 'the provider was never asked');
    }

    public function testTheDailyCapStopsEverySendAndTellsTheAdminsOnce(): void
    {
        $this->boot(dailyCap: 3);
        $admin = $this->person('ada@example.org', 'admin');
        $this->person('max@example.org', 'member');

        foreach (range(1, 3) as $number) {
            self::assertNull($this->code('+44740012345' . $number, null, '192.0.2.' . $number));
        }
        self::assertSame(SmsFailure::RateLimited, $this->code('+447400123459', null, '192.0.2.9'));
        self::assertSame(SmsFailure::RateLimited, $this->code('+447400123458', null, '192.0.2.8'), 'codes too');
        self::assertCount(3, $this->sent);

        self::assertSame(['Text messages stopped for today on Demo'], $this->mail->subjectsTo('ada@example.org'), 'the admin is told once');
        self::assertSame([], $this->mail->subjectsTo('max@example.org'), 'only people who manage text messages');
        $body = (string) $this->mail->sent[0]->getTextBody();
        self::assertStringContainsString('its daily limit', $body);
        self::assertStringNotContainsString('7400', $body, 'no number in the email');

        $browser = new Browser($this->site->kernel, 'http://example.org');
        $browser->submit('/login', ['email' => 'ada@example.org', 'password' => 'Correct horse battery staple 7!']);
        $page = (string) $browser->request('GET', '/admin/sms')->getBody();
        self::assertStringContainsString('Sent today: 3 of 3 message parts', $page);
        self::assertStringContainsString('No more text messages are sent today.', $page);

        $this->clock->advance(86400);
        self::assertNull($this->code('+447400123457', null, '192.0.2.7'), 'the next day sending starts again');
        self::assertSame(['Text messages stopped for today on Demo'], $this->mail->subjectsTo('ada@example.org'));
        unset($admin);
    }

    private function boot(int $dailyCap = 200): void
    {
        $this->site = new KernelSite('sms_abuse', tenant: ['sms' => ['provider' => 'twilio', 'account' => 'AC' . '0123456789abcdef0123456789abcdef', 'sender' => 'SightPress', 'daily_cap' => $dailyCap]], variables: ['SMS_API_KEY' => 'canary5f2b9c1d7e4a']);
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $this->mail = new RecordingMail();
        // Ten in the morning, so a day's count isn't split by midnight.
        $this->clock = new FixedClock(new DateTimeImmutable('today 10:00', new \DateTimeZone('UTC')));
        $tenant->set(ClockInterface::class, $this->clock);
        $tenant->set(MailSender::class, $this->mail);
        $tenant->set(OutboundHttp::INNER, new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $form);
            $this->sent[] = is_string($form['To'] ?? null) ? $form['To'] : '';

            return new MockResponse('{"sid":"SM' . count($this->sent) . '"}', ['http_code' => 201]);
        }));
        Services::get($tenant, SiteModules::class)->turnOn($this->site->site(), 'sms', null);
        Services::get($tenant, SiteContainerFactory::class)->evict('demo');
    }

    /**
     * Sends a code the way the pages do. Returns why it was refused, or null when it went.
     */
    private function code(string $number, ?int $accountId, string $client): ?SmsFailure
    {
        try {
            Services::get($this->site->container(), TextMessages::class)->sendCode(new PhoneNumber($number), '123 456 is your code for Demo.', $accountId, $client);

            return null;
        } catch (SmsRefused $refused) {
            return $refused->failure;
        }
    }

    private function person(string $email, string $role): int
    {
        $users = Services::get($this->site->container(), UserRepository::class);
        $user = new User($email, 'Ada', 'Lovelace', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash('Correct horse battery staple 7!'), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $users->save($user);
        $roles = Services::get($this->site->container(), RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));

        return (int) $user->id();
    }
}
