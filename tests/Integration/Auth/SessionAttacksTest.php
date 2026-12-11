<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Auth;

use DateTimeImmutable;
use DI\Container;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Http\Session\SessionMiddleware;
use SightPress\Core\Http\Session\SessionStore;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * Accounts under attack (H-1.4), sessions: an id someone planted is never adopted (session fixation), a cookie set
 * for the whole domain from a sub-domain can't stand in for the site's own (cookie tossing), and a new password signs
 * out every other session and "keep me signed in" device. Through the whole kernel, over HTTPS.
 */
#[CoversNothing]
final class SessionAttacksTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private const string ORIGIN = 'https://example.org';

    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('session_attacks');
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $tenant->set(MailSender::class, new RecordingMail());
        $this->person('max@example.org');
        $this->person('eve@example.org');
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testAnIdThatTheServerDidNotMakeIsNeverAdopted(): void
    {
        $planted = str_repeat('A', 43);
        $victim = new Browser($this->site->kernel, self::ORIGIN);
        $victim->cookies[SessionMiddleware::SECURE_COOKIE] = $planted;

        self::assertSame(303, $victim->submit('/login', ['email' => 'max@example.org', 'password' => self::PASSWORD])->getStatusCode());

        self::assertNotSame($planted, $victim->cookies[SessionMiddleware::SECURE_COOKIE]);
        self::assertNull($this->store()->read($planted), 'nothing was ever kept under the planted id');
        self::assertSame(200, $victim->request('GET', '/account')->getStatusCode());
    }

    public function testSigningInGivesTheSessionANewIdSoAPlantedRealOneIsWorthless(): void
    {
        // Someone opens the sign-in page to get a real session, and gets its id into the victim's browser.
        $attacker = new Browser($this->site->kernel, self::ORIGIN);
        $attacker->request('GET', '/login');
        $planted = $attacker->cookies[SessionMiddleware::SECURE_COOKIE] ?? self::fail('The sign-in page sets a session.');
        $victim = new Browser($this->site->kernel, self::ORIGIN);
        $victim->cookies[SessionMiddleware::SECURE_COOKIE] = $planted;

        self::assertSame(303, $victim->submit('/login', ['email' => 'max@example.org', 'password' => self::PASSWORD])->getStatusCode());

        self::assertNotSame($planted, $victim->cookies[SessionMiddleware::SECURE_COOKIE], 'a new id at sign-in');
        self::assertNull($this->store()->read($planted), 'and the old one is gone');
        self::assertSame(303, $attacker->request('GET', '/account')->getStatusCode(), 'the planted id signs nobody in');
        self::assertStringStartsWith('/login', $attacker->request('GET', '/account')->getHeaderLine('Location'));
    }

    public function testACookieTossedFromASubDomainIsIgnored(): void
    {
        // A sub-domain (or a page on plain HTTP) can set `sightpress_session` for the whole domain, but never a
        // `__Host-` cookie: over HTTPS the site reads only its `__Host-` cookie.
        $eve = new Browser($this->site->kernel, self::ORIGIN);
        $eve->submit('/login', ['email' => 'eve@example.org', 'password' => self::PASSWORD]);
        $evesSession = $eve->cookies[SessionMiddleware::SECURE_COOKIE] ?? self::fail('Eve is signed in.');

        $victim = new Browser($this->site->kernel, self::ORIGIN);
        $victim->cookies[SessionMiddleware::COOKIE] = $evesSession;
        $page = $victim->request('GET', '/account');
        self::assertSame(303, $page->getStatusCode(), 'the tossed cookie doesn\'t sign the victim in as Eve');

        $signedIn = $victim->submit('/login', ['email' => 'max@example.org', 'password' => self::PASSWORD, 'remember' => '1']);
        self::assertSame(303, $signedIn->getStatusCode());
        foreach ([$page, $signedIn] as $response) {
            foreach ($response->getHeader('Set-Cookie') as $cookie) {
                self::assertStringStartsWith('__Host-', $cookie, 'every cookie is bound to this host');
                self::assertStringContainsString('; Secure', $cookie);
                self::assertStringContainsString('Path=/', $cookie);
                self::assertStringNotContainsStringIgnoringCase('Domain=', $cookie);
            }
        }
        $account = (string) $victim->request('GET', '/account')->getBody();
        self::assertStringContainsString('value="Max" name="first_name"', $account, 'the victim is themselves');
        self::assertStringNotContainsString('value="Eve"', $account);
    }

    public function testANewPasswordSignsOutEveryOtherSessionAndDevice(): void
    {
        $phone = new Browser($this->site->kernel, self::ORIGIN);
        self::assertSame(303, $phone->submit('/login', ['email' => 'max@example.org', 'password' => self::PASSWORD, 'remember' => '1'])->getStatusCode());
        $remembered = $phone->cookies['__Host-sightpress_remember'] ?? self::fail('The phone is remembered.');
        $laptop = new Browser($this->site->kernel, self::ORIGIN);
        self::assertSame(303, $laptop->submit('/login', ['email' => 'max@example.org', 'password' => self::PASSWORD])->getStatusCode());
        $before = $laptop->cookies[SessionMiddleware::SECURE_COOKIE] ?? null;

        $changed = $laptop->submit('/account/password', ['current_password' => self::PASSWORD, 'new_password' => 'A brand new passphrase for Max 9!']);
        self::assertSame([303, '/account'], [$changed->getStatusCode(), $changed->getHeaderLine('Location')]);

        self::assertNotSame($before, $laptop->cookies[SessionMiddleware::SECURE_COOKIE] ?? null, 'this browser gets a new id');
        self::assertSame(200, $laptop->request('GET', '/account')->getStatusCode(), 'and stays signed in');
        self::assertSame(303, $this->signedOut($phone->request('GET', '/account')), 'the other session is signed out');
        $phone->cookies = ['__Host-sightpress_remember' => $remembered];
        self::assertSame(303, $this->signedOut($phone->request('GET', '/account')), 'and its "keep me signed in" device is forgotten');
        self::assertSame(422, new Browser($this->site->kernel, self::ORIGIN)->submit('/login', ['email' => 'max@example.org', 'password' => self::PASSWORD])->getStatusCode(), 'the old password is gone');
    }

    private function signedOut(ResponseInterface $response): int
    {
        self::assertStringStartsWith('/login', $response->getHeaderLine('Location'));

        return $response->getStatusCode();
    }

    private function store(): SessionStore
    {
        return Services::get($this->site->container(), SessionStore::class);
    }

    private function person(string $email): void
    {
        $users = Services::get($this->site->container(), UserRepository::class);
        $user = new User($email, $email === 'max@example.org' ? 'Max' : 'Eve', 'Müller', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $users->save($user);
        $roles = Services::get($this->site->container(), RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('member') ?? throw new \LogicException('member'));
    }
}
