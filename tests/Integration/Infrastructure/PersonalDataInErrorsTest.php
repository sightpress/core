<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Infrastructure;

use DateTimeImmutable;
use DI\Container;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Http\OutboundHttp;
use SightPress\Core\Infrastructure\Logging\LoggerFactory;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\Modules\CanaryModule;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

/**
 * No personal data in errors (H-1.8, ADR-0103): a canary email address, phone number, name and IP address go
 * through every error path — a validation error, an exception in a handler, a database error (a unique constraint on
 * the email address), a failed outbound request and one refused, a failed email and text message, a failing
 * scheduled job and command, `system:check`, and the log at every level on every channel. In production the canary
 * shows on no error page, in no command output and in no log line; in debug mode it shows on the page and the
 * terminal, never in the log.
 */
#[CoversNothing]
final class PersonalDataInErrorsTest extends TestCase
{
    private const string ACCOUNT = 'AC' . '0123456789abcdef0123456789abcdef';

    private KernelSite $site;

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testInProductionTheCanaryIsInNoErrorPageCommandOutputOrLogLine(): void
    {
        $this->boot(debug: false);
        $browser = new Browser($this->site->kernel, 'https://example.org', CanaryModule::IP);
        $person = self::person();

        // A validation error: the address is outside the tenant's email policy, the password too short.
        Services::get($this->site->container(), SiteSettings::class)->set('people.registration', '1');
        $refused = $browser->submit('/register', ['first_name' => CanaryModule::FIRST_NAME, 'last_name' => CanaryModule::LAST_NAME, 'email' => CanaryModule::EMAIL, 'password' => 'short', 'timezone' => 'Europe/London']);
        self::assertSame(422, $refused->getStatusCode());

        // An exception in a handler, a database error, a failed and a refused outbound request: HTML and JSON.
        foreach (['exception', 'database', 'outbound', 'refused'] as $how) {
            foreach (['text/html', 'application/json'] as $accept) {
                $response = $browser->request('GET', '/canary?' . http_build_query(['how' => $how] + $person), [], ['Accept' => $accept]);
                self::assertSame(500, $response->getStatusCode(), $how);
                self::assertNoCanary((string) $response->getBody(), $how . ' page');
            }
        }

        // A failed email: the mail server refuses the canary's address.
        $page = $browser->submit('/login/forgot', ['email' => CanaryModule::EMAIL]);
        self::assertSame(500, $page->getStatusCode());
        self::assertNoCanary((string) $page->getBody(), 'failed email page');

        // A failed text message: the provider refuses the number, naming it in its answer.
        $console = $this->console();
        self::assertSame(1, $console->run(['command' => 'site:sms:test', 'slug' => 'demo', '--to' => CanaryModule::PHONE], ['capture_stderr_separately' => true]));
        self::assertNoCanary($console->getDisplay() . $console->getErrorOutput(), 'site:sms:test');

        // A scheduled job and a command that fail naming the person.
        $console = $this->console();
        self::assertSame(1, $console->run(['command' => 'schedule:run'], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('Could not text <[email]> on [phone] from [ip].', $console->getErrorOutput());
        self::assertNoCanary($console->getDisplay() . $console->getErrorOutput(), 'schedule:run');
        $console = $this->console();
        $console->run(['command' => 'example:fail', '--email' => CanaryModule::EMAIL, '--first-name' => CanaryModule::FIRST_NAME, '-v' => true], ['capture_stderr_separately' => true]);
        self::assertStringContainsString('Failed for [name] <[email]>', $console->getErrorOutput());
        self::assertNoCanary($console->getDisplay() . $console->getErrorOutput(), 'a failing command');

        // system:check names the account outside the email policy only by number.
        $console = $this->console();
        $console->run(['command' => 'system:check'], ['capture_stderr_separately' => true]);
        self::assertStringContainsString('with an email address outside email_policy', $console->getDisplay());
        self::assertNoCanary($console->getDisplay() . $console->getErrorOutput(), 'system:check');

        // The log at every level, on the app channel and another one: email, phone and IP written in the message, the
        // name as a known field of the context (a name in free text can't be recognised, see ADR-0103).
        $loggers = [Services::get($this->site->kernel->container(), LoggerInterface::class), Services::get($this->site->kernel->container(), LoggerFactory::class)->create('security')];
        foreach ($loggers as $logger) {
            foreach (Level::cases() as $level) {
                $logger->log($level->toPsrLogLevel(), sprintf('{first_name} {last_name} <%s> %s from %s', CanaryModule::EMAIL, CanaryModule::PHONE, CanaryModule::IP), [
                    'first_name' => CanaryModule::FIRST_NAME,
                    'last_name' => CanaryModule::LAST_NAME,
                    'email' => CanaryModule::EMAIL,
                    'to' => CanaryModule::PHONE,
                    'ip' => CanaryModule::IP,
                    'exception' => new \RuntimeException(CanaryModule::EMAIL . ' ' . CanaryModule::PHONE),
                ]);
            }
        }

        $log = $this->site->project->log();
        self::assertStringContainsString('GET /canary failed with 500', $log);
        self::assertStringContainsString('app.DEBUG: ', $log);
        self::assertStringContainsString('Texting [name] [name] failed.', $log);
        self::assertStringContainsString('security.EMERGENCY: ', $log);
        self::assertStringContainsString('[email]', $log);
        self::assertNoCanary($log, 'the log');
    }

    public function testInDebugModeTheCanaryIsOnlyOnThePageAndTheTerminal(): void
    {
        $this->boot(debug: true);
        $browser = new Browser($this->site->kernel, 'https://example.org', CanaryModule::IP);

        $page = (string) $browser->request('GET', '/canary?' . http_build_query(['how' => 'exception'] + self::person()))->getBody();
        self::assertStringContainsString(CanaryModule::EMAIL, $page);
        self::assertStringContainsString(CanaryModule::FIRST_NAME, $page);

        $console = $this->console();
        $console->run(['command' => 'example:fail', '--email' => CanaryModule::EMAIL, '--first-name' => CanaryModule::FIRST_NAME], ['capture_stderr_separately' => true]);
        self::assertStringContainsString('Failed for ' . CanaryModule::FIRST_NAME . ' <' . CanaryModule::EMAIL . '>', $console->getErrorOutput());

        $log = $this->site->project->log();
        self::assertStringContainsString('GET /canary failed with 500', $log);
        self::assertStringContainsString('A command failed', $log);
        self::assertNoCanary($log, 'the log in debug mode');
    }

    private function boot(bool $debug): void
    {
        $this->site = new KernelSite(
            'personal_data_' . ($debug ? 'debug' : 'production'),
            environment: 'production',
            extraModules: [new ModuleCandidate(new CanaryModule(), 'acme/canary', '*')],
            tenant: [
                'log' => ['level' => 'debug'],
                'email_policy' => ['domains' => ['policy.test']],
                'sms' => ['provider' => 'twilio', 'account' => self::ACCOUNT, 'sender' => 'SightPress'],
            ],
            variables: ['SMS_API_KEY' => 'key-for-tests', 'APP_DEBUG' => $debug ? '1' : '0'],
        );
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $tenant->set(OutboundHttp::INNER, new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'twilio')
            ? new MockResponse(sprintf('{"code":21211,"message":"The \'To\' number %s is not valid for %s."}', CanaryModule::PHONE, CanaryModule::EMAIL), ['http_code' => 400])
            : new MockResponse('Server error for ' . CanaryModule::EMAIL, ['http_code' => 500])));
        $tenant->set(MailSender::class, new class () implements MailSender {
            public function send(Email $email): void
            {
                throw new TransportException(sprintf('Expected response code "250" but got code "550", with message "550 5.1.1 <%s>: Recipient address rejected".', $email->getTo()[0]->getAddress()));
            }
        });
        $users = Services::get($this->site->container(), UserRepository::class);
        foreach ([CanaryModule::EMAIL => [CanaryModule::FIRST_NAME, CanaryModule::LAST_NAME], 'other@example.org' => ['Other', 'Person']] as $email => [$first, $last]) {
            $user = new User($email, $first, $last, 'Europe/London', new DateTimeImmutable());
            $users->save($user);
        }
        Services::get($tenant, SiteModules::class)->turnOn($this->site->site(), 'sms', null);
        Services::get($tenant, SiteContainerFactory::class)->evict('demo');
    }

    private function console(): ApplicationTester
    {
        $application = $this->site->kernel->console();
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    /**
     * @return array<string, string>
     */
    private static function person(): array
    {
        return ['first_name' => CanaryModule::FIRST_NAME, 'last_name' => CanaryModule::LAST_NAME, 'email' => CanaryModule::EMAIL, 'phone' => CanaryModule::PHONE];
    }

    private static function assertNoCanary(string $text, string $where): void
    {
        foreach (['canary.h18', 'canary%2Eh18', CanaryModule::FIRST_NAME, CanaryModule::LAST_NAME, '7700900461', '7700 900461', CanaryModule::IP] as $canary) {
            self::assertStringNotContainsStringIgnoringCase($canary, $text, sprintf('%s shows "%s"', $where, $canary));
        }
    }
}
