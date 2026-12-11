<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Template;

use DateTimeImmutable;
use DI\Container;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * Someone whose language isn't offered (a region taken out of the offered list, say) reads the admin panel, their
 * account screens and their emails in the tenant's admin language, and each says so in its `lang` (WCAG 3.1.1), so a
 * screen reader doesn't read British English with a Dutch voice.
 */
#[CoversNothing]
final class UnofferedLanguageTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    private RecordingMail $mail;

    protected function setUp(): void
    {
        $this->site = new KernelSite('unoffered_language');
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $tenant->set(MailSender::class, $this->mail = new RecordingMail());
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now, locale: 'nl-NL');
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('admin') ?? throw new \LogicException('admin'));
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testTheAdminAccountScreensAndEmailsSayTheyAreInTheLanguageTheyAreShownIn(): void
    {
        $ada = new Browser($this->site->kernel, 'https://example.org');
        $ada->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);

        foreach (['/admin', '/admin/pages', '/account', '/account/password', '/account/email', '/account/data', '/account/delete'] as $path) {
            $html = (string) $ada->request('GET', $path)->getBody();
            self::assertStringContainsString('<html lang="en-GB" dir="ltr"', $html, $path);
            self::assertStringNotContainsString('nl-NL', $html, $path);
        }

        $ada->submit('/account/password', ['current_password' => self::PASSWORD, 'new_password' => 'A brand new passphrase for Ada 9!']);
        self::assertNotSame([], $this->mail->sent);
        $email = $this->mail->sent[array_key_last($this->mail->sent)];
        self::assertStringContainsString('<html lang="en-GB" dir="ltr">', (string) $email->getHtmlBody());
    }
}
