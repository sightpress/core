<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Privacy;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\Contract\AgeConfirmation;
use SightPress\Core\Auth\Contract\SignUp;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestDatabases;
use SightPress\Core\Tests\Support\TestProject;
use SightPress\Core\User\UserRepository;
use Symfony\Component\Console\Tester\ApplicationTester;
use Psr\Container\ContainerInterface;

/**
 * Every form that asks for personal data says what it is for and links to the Privacy Policy, and no choice on any of
 * them is ticked for the person (GD-7).
 */
#[CoversNothing]
final class NoticesTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private TestProject $project;

    private Kernel $kernel;

    private ContainerInterface $site;

    protected function setUp(): void
    {
        $this->project = new TestProject(['sms' => ['provider' => 'twilio', 'account' => 'AC' . str_repeat('0', 32), 'sender' => 'SightPress']]);
        $application = $this->kernel()->console();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run([
            'command' => 'site:create',
            'slug' => 'demo',
            '--domain' => 'demo.example',
            '--db' => TestDatabases::dsn('demo', $this->project->path() . '/sites', create: false),
            '--create-db' => true,
            '--owner-type' => 'organization',
            '--locale' => 'en-GB,pt-PT',
            '--admin-email' => 'ada@example.org',
            '--admin-first-name' => 'Ada',
            '--admin-last-name' => 'Lovelace',
        ], ['interactive' => false, 'capture_stderr_separately' => true]), $tester->getErrorOutput());
        $this->kernel = $this->kernel();
        $site = Services::get($this->kernel->container(), SiteRepository::class)->find('demo');
        self::assertNotNull($site);
        Services::get($this->kernel->container(), SiteModules::class)->turnOn($site, 'sms', null);
        Services::get($this->kernel->container(), SiteContainerFactory::class)->evict('demo');
        $this->site = Services::get($this->kernel->container(), SiteContainerFactory::class)->forSite($site);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testEveryFormSaysWhyAndTicksNothing(): void
    {
        Services::get($this->site, SiteSettings::class)->set(SignUp::SETTING, '1');
        Services::get($this->site, SiteSettings::class)->set(AgeConfirmation::SETTING, '16');
        $visitor = new Browser($this->kernel, 'https://demo.example');
        $this->assertNotice((string) $visitor->request('GET', '/register')->getBody(), '/privacy');
        $this->assertNotice((string) $visitor->request('GET', '/contact')->getBody(), '/privacy');
        $this->assertNotice((string) $visitor->request('GET', '/pt-pt/contacto')->getBody(), '/pt-pt/privacidade');
        self::assertStringContainsString('Usamos o seu nome, endereço de email e mensagem apenas', (string) $visitor->request('GET', '/pt-pt/contacto')->getBody(), 'in the page’s language');

        $users = Services::get($this->site, UserRepository::class);
        $ada = $users->findByEmail('ada@example.org');
        self::assertNotNull($ada);
        $ada->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        $ada->activate(new DateTimeImmutable());
        $users->save($ada);
        $browser = new Browser($this->kernel, 'https://demo.example');
        self::assertSame(303, $browser->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD])->getStatusCode());
        $this->assertNotice((string) $browser->request('GET', '/account')->getBody(), '/privacy');
        $this->assertNotice((string) $browser->request('GET', '/account/phone')->getBody(), '/privacy');
        $users->confirmPhone((int) $ada->id(), '+447400123456', null);
        $phone = (string) $browser->request('GET', '/account/phone')->getBody();
        self::assertStringContainsString('name="texts"', $phone);
        $this->assertNotice($phone, '/privacy');
    }

    private function kernel(): Kernel
    {
        return Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET, 'SMS_API_KEY' => 'key']);
    }

    private function assertNotice(string $html, string $policy): void
    {
        self::assertSame(1, preg_match('#<p class="field-hint" id="([a-z0-9-]+-privacy)">[^<]{20,} <a href="' . preg_quote($policy, '#') . '">#', $html, $notice), $html);
        self::assertStringContainsString('<button type="submit" aria-describedby="' . $notice[1] . '">', $html);
        self::assertDoesNotMatchRegularExpression('#<input type="(checkbox|radio)"[^>]*\schecked#', $html, 'nothing is ticked for the person');
    }
}
