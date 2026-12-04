<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Privacy\Erasure;

use DateTimeImmutable;
use DI\Container;
use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use SightPress\Core\Audit\AuditFilter;
use SightPress\Core\Audit\AuditLog;
use SightPress\Core\Auth\Contract\DeactivatedSignIn;
use SightPress\Core\Auth\CurrentPassword;
use SightPress\Core\Auth\Http\LoginHandler;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Auth\SignIn;
use SightPress\Core\Auth\SignInResult;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Infrastructure\Privacy\Row;
use SightPress\Core\Privacy\Command\EraseUserCommand;
use SightPress\Core\Privacy\Command\ReapplyErasuresCommand;
use SightPress\Core\Privacy\Contract\ErasureKeyReport;
use SightPress\Core\Privacy\Erasure\CancelErasure;
use SightPress\Core\Privacy\Erasure\ErasureEntry;
use SightPress\Core\Privacy\Erasure\ErasureJob;
use SightPress\Core\Privacy\Erasure\ErasureKey;
use SightPress\Core\Privacy\Erasure\ErasureLog;
use SightPress\Core\Privacy\Erasure\ErasureLogData;
use SightPress\Core\Privacy\Erasure\ErasureMail;
use SightPress\Core\Privacy\Erasure\ErasureRefused;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Privacy\Erasure\PersonEraser;
use SightPress\Core\Privacy\Erasure\ReapplyErasures;
use SightPress\Core\Privacy\Erasure\SignedInDevices;
use SightPress\Core\Privacy\Http\DeleteAccountHandler;
use SightPress\Core\Privacy\Http\DeleteUserHandler;
use SightPress\Core\Privacy\Http\UserDataHandler;
use SightPress\Core\Privacy\Http\UserDataTarget;
use SightPress\Core\Privacy\PrivacyRequest;
use SightPress\Core\Privacy\PrivacyRequests;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Core\Site\SessionPersonalData;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tenant\TenantConfigException;
use SightPress\Core\Tests\Support\ArrayCommandInput;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingLogger;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\Tests\Support\RecordingOutput;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\User\AccountAdministration;
use SightPress\Core\User\Contract\AccountException;
use SightPress\Core\User\Contract\AccountPreferences;
use SightPress\Core\User\Contract\AccountRoster;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\Privacy\AccountData;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Console\Command;
use SightPress\Module\Event\AccountChanged;
use SightPress\Module\Privacy\UserRef;
use Symfony\Component\Mime\Email;

/**
 * *Delete your account* end to end (GD-4): a person and an admin deleting an account, the waiting time and cancelling it,
 * the only admin, erasing again after a restored backup, and what goes wrong.
 */
#[CoversClass(Erasures::class)]
#[CoversClass(PersonEraser::class)]
#[CoversClass(ErasureLog::class)]
#[CoversClass(ErasureKey::class)]
#[CoversClass(ErasureEntry::class)]
#[CoversClass(ErasureLogData::class)]
#[CoversClass(ErasureMail::class)]
#[CoversClass(ErasureJob::class)]
#[CoversClass(ErasureRefused::class)]
#[CoversClass(CancelErasure::class)]
#[CoversClass(ReapplyErasures::class)]
#[CoversClass(SignedInDevices::class)]
#[CoversClass(ErasureKeyReport::class)]
#[CoversClass(DeleteAccountHandler::class)]
#[CoversClass(DeleteUserHandler::class)]
#[CoversClass(UserDataHandler::class)]
#[CoversClass(UserDataTarget::class)]
#[CoversClass(EraseUserCommand::class)]
#[CoversClass(ReapplyErasuresCommand::class)]
#[CoversClass(PrivacyRequests::class)]
#[CoversClass(DeactivatedSignIn::class)]
#[CoversClass(CurrentPassword::class)]
#[CoversClass(SignIn::class)]
#[CoversClass(SignInResult::class)]
#[CoversClass(LoginHandler::class)]
#[CoversClass(AccountAdministration::class)]
#[CoversClass(UserRepository::class)]
#[CoversClass(User::class)]
#[CoversClass(SessionPersonalData::class)]
#[CoversClass(TenantConfig::class)]
#[CoversClass(\SightPress\Core\Template\TemplateExtension::class)]
#[CoversClass(\SightPress\Core\Privacy\Contract\PersonalDataInventory::class)]
#[CoversClass(\SightPress\Core\Http\Session\DatabaseSessionStore::class)]
#[UsesNamespace('SightPress\Core')]
final class ErasuresTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    private RecordingMail $mail;

    protected function setUp(): void
    {
        $this->boot();
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    /**
     * @param array<string, mixed>  $privacy
     * @param array<string, string> $variables
     */
    private function boot(array $privacy = [], array $variables = []): void
    {
        $this->site = new KernelSite('erasures', tenant: ['privacy' => $privacy], variables: $variables);
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $tenant->set(MailSender::class, $this->mail = new RecordingMail());
    }

    public function testAPersonDeletesTheirAccountAndItIsErasedAfterAWeek(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $browser = $this->signIn('bea@example.org');
        $phone = $this->signIn('bea@example.org');
        self::assertStringContainsString('href="/account/delete"', (string) $browser->request('GET', '/account')->getBody());
        $opened = $browser->request('GET', '/account/delete');
        self::assertSame(200, $opened->getStatusCode(), 'nothing is refused before the form is sent');
        $page = (string) $opened->getBody();
        foreach (['<h1>Delete your account</h1>', 'What is deleted', '<li>Your profile picture</li>', 'What stays, without names or contact details', 'Pages belong to the site, so they stay', 'What stays as it is', 'The account is deleted after 7 days; to keep it, sign in before then.'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertSame(422, $browser->submit('/account/delete', [])->getStatusCode());
        self::assertSame(422, $browser->submit('/account/delete', ['current_password' => 'wrong'])->getStatusCode());
        self::assertNull($this->erasures()->waiting($bea));

        $deleted = $browser->submit('/account/delete', ['current_password' => self::PASSWORD]);
        self::assertSame([303, '/login'], [$deleted->getStatusCode(), $deleted->getHeaderLine('Location')]);
        self::assertStringContainsString('It will be deleted in 7 days. To keep it, sign in before then.', (string) $browser->request('GET', '/login')->getBody());
        self::assertSame(303, $phone->request('GET', '/account')->getStatusCode(), 'signed out everywhere');
        self::assertSame(['Your account on Demo will be deleted'], $this->mail->subjectsTo('bea@example.org'));
        self::assertStringNotContainsString('http', (string) $this->mail->sent[0]->getTextBody(), 'no link');
        self::assertStringContainsString('To keep it, sign in before then.', (string) $this->mail->sent[0]->getTextBody());
        self::assertSame($this->erasures()->waiting($bea)?->id, $this->erasures()->schedule($bea, $bea, $this->now())?->id, 'once');

        self::assertSame(['erased' => 0, 'failed' => 0, 'cancelled' => 0], $this->erasures()->runDue($this->now()->modify('+6 days')));
        $due = new ScheduleDue($this->site->site(), $this->site->container(), $this->now()->modify('+7 days'));
        new ErasureJob()($due);
        new ErasureJob()($due);
        self::assertSame(['Deleted accounts: 1 erased, 0 failed, 0 cancelled.'], $due->lines());
        $user = $this->users()->find($bea);
        self::assertNotNull($user);
        self::assertSame([true, AccountData::tombstoneEmail($bea), 'Former user', 'Former user', false], [$user->isFormerUser(), $user->email(), $user->effectiveName(), $user->fullName(), $user->isActive()]);
        self::assertSame(['Your account on Demo will be deleted', 'Your account on Demo has been deleted'], $this->mail->subjectsTo('bea@example.org'));
        self::assertSame('privacy.erased', $this->lastAudit()[0]);
        self::assertSame(303, $browser->request('GET', '/account/delete')->getStatusCode(), 'signed out');
        $this->user('bea@example.org', 'editor');
        self::assertSame(303, $this->signIn('bea@example.org')->request('GET', '/login')->getStatusCode(), 'the address is free again');
    }

    public function testSigningInCancelsTheDeletion(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $this->erasures()->schedule($bea, $bea, $this->now());
        $browser = new Browser($this->site->kernel, 'http://example.org');
        self::assertSame(422, $browser->submit('/login', ['email' => 'bea@example.org', 'password' => 'wrong'])->getStatusCode());
        self::assertNotNull($this->erasures()->waiting($bea));

        $browser = $this->signIn('bea@example.org');
        self::assertStringContainsString('Welcome back. Your account won’t be deleted.', (string) $browser->request('GET', '/account')->getBody());
        self::assertNull($this->erasures()->waiting($bea));
        self::assertContains('privacy.erasure_cancelled', array_map(static fn ($entry): string => $entry->action, Services::get($this->site->container(), AuditLog::class)->find(new AuditFilter(), 10)));
        self::assertSame(['erased' => 0, 'failed' => 0, 'cancelled' => 0], $this->erasures()->runDue($this->now()->modify('+8 days')));
        self::assertFalse($this->erasures()->cancel($bea, null, $this->now()), 'nothing waits');
    }

    public function testAnAccountAnAdminHadDeactivatedStaysDeactivated(): void
    {
        $ada = $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $roster = Services::get($this->site->container(), AccountRoster::class);
        $roster->deactivate($bea, $ada);
        $this->erasures()->schedule($bea, $ada, $this->now());
        self::assertSame([], $this->mail->sent, 'they can do nothing about it');

        self::assertSame(422, new Browser($this->site->kernel, 'http://example.org')->submit('/login', ['email' => 'bea@example.org', 'password' => self::PASSWORD])->getStatusCode());
        self::assertNotNull($this->erasures()->waiting($bea));
        $this->erasures()->cancel($bea, $ada, $this->now());
        self::assertFalse($this->users()->find($bea)?->isActive());

        // Reactivating it cancels the deletion too.
        $this->erasures()->schedule($bea, $ada, $this->now());
        $roster->reactivate($bea, $ada);
        self::assertNull($this->erasures()->waiting($bea));
        self::assertTrue($this->users()->find($bea)?->isActive());

        // So does becoming able to sign in some other way before the next run.
        $this->erasures()->schedule($bea, $ada, $this->now());
        Services::get($this->site->container(), Connection::class)->update('users', ['status' => 'active'], ['id' => $bea]);
        $roster->reload($bea);
        self::assertSame(['erased' => 0, 'failed' => 0, 'cancelled' => 1], $this->erasures()->runDue($this->now()->modify('+8 days')));
        $cancel = Services::get($this->site->container(), CancelErasure::class);
        $cancel(new AccountChanged($bea, $ada, ['first_name']));
        $roster->reload(999);
    }

    public function testSomeoneWhoCannotSignInYetIsErasedOnTheNextRun(): void
    {
        $this->user('ada@example.org', 'admin');
        $user = new User('cleo@example.org', 'Cleo', 'Lind', 'Europe/London', new DateTimeImmutable());
        $this->users()->save($user);
        $id = (int) $user->id();
        $browser = new Browser($this->site->kernel, 'http://example.org');
        self::assertSame(303, $browser->request('GET', '/account/delete')->getStatusCode());

        $this->erasures()->schedule($id, null, $this->now());
        self::assertSame(1, $this->erasures()->runDue($this->now())['erased']);
        self::assertTrue($this->users()->find($id)?->isFormerUser());
        self::assertNull($this->erasures()->schedule($id, null, $this->now()), 'already erased');
        self::assertFalse($this->erasures()->eraseNow($id, null, $this->now()));
        $event = new DeactivatedSignIn($id);
        Services::get($this->site->container(), CancelErasure::class)($event);
        self::assertNull($event->notice());
    }

    public function testTheOnlyAdminIsNeverErased(): void
    {
        $ada = $this->user('ada@example.org', 'admin');
        $browser = $this->signIn('ada@example.org');
        $refused = $browser->submit('/account/delete', ['current_password' => self::PASSWORD]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('This is the only admin account that can sign in, so it can’t be deleted. Make someone else an admin first.', (string) $refused->getBody());

        // Both admins ask, and neither signs in again: the first to be due stays.
        $bea = $this->user('bea@example.org', 'admin');
        $this->erasures()->schedule($ada, $ada, $this->now());
        $connection = Services::get($this->site->container(), Connection::class);
        $connection->update('users', ['status' => 'deactivated'], ['id' => $bea]);
        Services::get($this->site->container(), AccountRoster::class)->reload($bea);
        self::assertSame(['erased' => 0, 'failed' => 1, 'cancelled' => 0], $this->erasures()->runDue($this->now()->modify('+8 days')));
        self::assertTrue($this->users()->find($ada)?->isActive(), 'and can sign in again');
        $connection->update('users', ['status' => 'deactivated'], ['id' => $ada]);
        Services::get($this->site->container(), AccountRoster::class)->reload($ada);
        Services::get($this->site->container(), PrivacyRequests::class)->add(PrivacyRequest::ERASURE, $ada, null, $this->now());
        self::assertSame(1, $this->erasures()->runDue($this->now())['failed']);
        self::assertFalse($this->users()->find($ada)?->isActive(), 'it was deactivated before');
    }

    public function testAnAdminDeletesAnAccount(): void
    {
        $ada = $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $admin = $this->signIn('ada@example.org');
        self::assertSame(403, $this->signIn('bea@example.org')->request('GET', '/admin/users/' . $ada . '/delete')->getStatusCode());
        self::assertSame(403, $admin->request('GET', '/admin/users/' . $ada . '/delete')->getStatusCode(), 'their own account is on My account');
        self::assertSame(404, $admin->request('GET', '/admin/users/999/delete')->getStatusCode());
        self::assertStringNotContainsString('user-data-delete-title', (string) $admin->request('GET', '/admin/users/' . $ada . '/data')->getBody());
        self::assertStringContainsString('See what is deleted and delete the account of Ada', (string) $admin->request('GET', '/admin/users/' . $bea . '/data')->getBody());

        $path = '/admin/users/' . $bea . '/delete';
        $page = (string) $admin->request('GET', $path)->getBody();
        self::assertStringContainsString('In 7 days. Until then the person can keep their account by signing in', $page);
        self::assertDoesNotMatchRegularExpression('#type="checkbox"[^>]* checked#', $page);
        self::assertSame(422, $admin->submit($path, ['op' => 'delete', 'when' => 'now'])->getStatusCode());
        self::assertSame(303, $admin->submit($path, ['op' => 'delete', 'when' => 'later', 'sure' => '1'])->getStatusCode());
        $data = (string) $admin->request('GET', '/admin/users/' . $bea . '/data')->getBody();
        self::assertStringContainsString('The account will be deleted on', $data);
        self::assertStringContainsString('Until then Ada can keep it by signing in.', $data);
        self::assertStringContainsString('The account will be deleted on', (string) $admin->request('GET', $path)->getBody());
        self::assertSame(303, $admin->submit($path, ['op' => 'cancel'])->getStatusCode());
        self::assertStringContainsString('The account of Ada won’t be deleted.', (string) $admin->request('GET', '/admin/users/' . $bea . '/data')->getBody());
        self::assertTrue($this->users()->find($bea)?->isActive());
        $admin->submit($path, ['op' => 'cancel']);

        $now = $admin->submit($path, ['op' => 'delete', 'when' => 'now', 'sure' => '1']);
        self::assertSame([303, '/admin/users'], [$now->getStatusCode(), $now->getHeaderLine('Location')]);
        $list = (string) $admin->request('GET', '/admin/users')->getBody();
        self::assertStringContainsString('The account is deleted. What the person wrote stays, under “Former user”.', $list);
        self::assertStringNotContainsString('former-user.invalid', $list, 'erased accounts aren’t listed');
        self::assertSame(404, $admin->request('GET', '/admin/users/' . $bea)->getStatusCode());
        self::assertSame(404, $admin->request('GET', '/admin/users/' . $bea . '/data')->getStatusCode());
        self::assertSame(['privacy.erased', $ada], $this->lastAudit());
        self::assertStringContainsString('Former user', (string) $admin->request('GET', '/admin/audit')->getBody());
        $this->expectException(AccountException::class);
        Services::get($this->site->container(), AccountRoster::class)->reactivate($bea, $ada);
    }

    public function testAnAdminCannotDeleteTheOnlyOtherThatCouldRunTheSite(): void
    {
        $ada = $this->user('ada@example.org', 'admin');
        $roles = Services::get($this->site->container(), RoleRepository::class);
        $helper = $this->user('bea@example.org', 'editor');
        Services::get($this->site->container(), \SightPress\Core\Rbac\RoleManager::class)->create('helper', 'Helper', ['admin.access', 'user.manage']);
        $roles->assign($helper, $roles->findRole('helper') ?? throw new \LogicException('helper'));
        $browser = $this->signIn('bea@example.org');
        $refused = $browser->submit('/admin/users/' . $ada . '/delete', ['op' => 'delete', 'when' => 'now', 'sure' => '1']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('This is the only admin account that can sign in', (string) $refused->getBody());
    }

    public function testWithoutAWaitingTimeTheAccountGoesOnTheNextRun(): void
    {
        $this->site->remove();
        $this->boot(['erasure_grace_days' => 0]);
        $ada = $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $browser = $this->signIn('bea@example.org');
        self::assertStringContainsString('the account is deleted within a few minutes. This can’t be undone.', (string) $browser->request('GET', '/account/delete')->getBody());
        self::assertStringContainsString('Within a few minutes', (string) $this->signIn('ada@example.org')->request('GET', '/admin/users/' . $bea . '/delete')->getBody());
        $browser->submit('/account/delete', ['current_password' => self::PASSWORD]);
        self::assertStringContainsString('It will be deleted within a few minutes.', (string) $browser->request('GET', '/login')->getBody());
        self::assertSame(1, $this->erasures()->runDue($this->now()->modify('+1 minute'))['erased']);
        self::assertGreaterThan(0, $ada);
        foreach ([-1, 31, '7'] as $wrong) {
            try {
                TenantConfig::fromArray(['privacy' => ['erasure_grace_days' => $wrong]], '/tmp/project');
                self::fail('Accepted.');
            } catch (TenantConfigException $exception) {
                self::assertStringContainsString('must be a whole number of days from 0 to 30', $exception->getMessage());
            }
        }
    }

    public function testTooManyPasswordsAreRefused(): void
    {
        $this->user('ada@example.org', 'admin');
        $this->user('bea@example.org', 'editor');
        $browser = $this->signIn('bea@example.org');
        for ($i = 0; $i < 5; ++$i) {
            $browser->submit('/account/delete', ['current_password' => 'wrong']);
        }
        self::assertStringContainsString('too many times', (string) $browser->submit('/account/delete', ['current_password' => self::PASSWORD])->getBody());
    }

    public function testAnErasureThatFailsErasesNothingAndIsTriedAgain(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $connection = Services::get($this->site->container(), Connection::class);
        $connection->executeStatement('ALTER TABLE invitations RENAME TO invitations_gone');
        $admin = $this->signIn('ada@example.org');
        $failed = $admin->submit('/admin/users/' . $bea . '/delete', ['op' => 'delete', 'when' => 'now', 'sure' => '1']);
        self::assertSame('/admin/users/' . $bea . '/data', $failed->getHeaderLine('Location'));
        self::assertStringContainsString('The account couldn’t be deleted now. It will be tried again within an hour.', (string) $admin->request('GET', '/admin/users/' . $bea . '/data')->getBody());
        $command = $this->command(EraseUserCommand::class);
        self::assertSame(1, $command->run(new ArrayCommandInput(['slug' => 'demo', 'email' => 'bea@example.org'], flags: ['now']), new RecordingOutput()));
        self::assertSame('bea@example.org', $connection->fetchOne('SELECT email FROM users WHERE id = ?', [$bea]));
        self::assertSame(1, Row::int($connection->fetchOne('SELECT COUNT(*) FROM user_role WHERE user_id = ?', [$bea])), 'nothing is half erased');

        $connection->executeStatement('ALTER TABLE invitations_gone RENAME TO invitations');
        $connection->update('users', ['status' => 'deactivated'], ['id' => $bea]);
        Services::get($this->site->container(), AccountRoster::class)->reload($bea);
        self::assertSame(0, $this->erasures()->runDue($this->now()->modify('+30 minutes'))['erased']);
        self::assertSame(1, $this->erasures()->runDue($this->now()->modify('+2 hours'))['erased']);
    }

    public function testARunThatStoppedHalfwayIsDoneAgainAndNobodyErasesTwice(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $requests = Services::get($this->site->container(), PrivacyRequests::class);
        $request = $this->erasures()->schedule($bea, $bea, $this->now());
        self::assertNotNull($request);
        self::assertTrue($requests->start($request->id, $this->now()));
        self::assertFalse($this->erasures()->eraseNow($bea, null, $this->now()), 'another run has it');
        self::assertSame(0, $this->erasures()->runDue($this->now()->modify('+10 minutes'))['erased']);
        self::assertSame(1, $this->erasures()->runDue($this->now()->modify('+8 days'))['erased']);
        $requests->add(PrivacyRequest::ERASURE, 999, null, $this->now());
        $this->erasures()->runDue($this->now());
        self::assertNull($this->erasures()->waiting(999), 'an account that is gone');
        self::assertFalse(Services::get($this->site->container(), PersonEraser::class)->erase(999, null, $this->now()));
    }

    public function testTheCommandDeletesAndCancels(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $command = $this->command(EraseUserCommand::class);
        self::assertSame(['site:user:erase', ['slug', 'email', 'now', 'cancel']], [$command->name(), array_map(static fn ($parameter): string => $parameter->name, $command->parameters())]);
        self::assertStringContainsString('Former user', $command->description());
        $run = fn (string $email, string ...$flags): array => $this->outputOf($command, ['email' => $email], [], array_values($flags));
        self::assertSame([1, 'The site "demo" has no account with that email address.'], $run('nobody@example.org'));
        self::assertSame([1, 'This is the only admin account that can sign in, so it can’t be deleted. Make someone else an admin first.'], $run('ada@example.org', 'now'));
        [$code, $text] = $run('bea@example.org');
        self::assertSame(0, $code);
        self::assertStringContainsString(sprintf('Account %d can\'t sign in any more and will be deleted by schedule:run from ', $bea), $text);
        self::assertSame([0, sprintf('Account %d won\'t be deleted.', $bea)], $run('bea@example.org', 'cancel'));
        self::assertSame([0, sprintf('Account %d wasn\'t waiting to be deleted.', $bea)], $run('bea@example.org', 'cancel'));
        [$code, $text] = $run('bea@example.org', 'now');
        self::assertSame([0, sprintf('Account %d is deleted. What the person wrote stays, under "Former user".', $bea)], [$code, $text]);
        self::assertSame(1, $run(AccountData::tombstoneEmail($bea))[0]);
    }

    public function testARestoredBackupIsErasedAgain(): void
    {
        $this->user('ada@example.org', 'admin');
        $container = $this->site->container();
        $connection = Services::get($container, Connection::class);
        $storage = Services::get($container, FilesystemOperator::class);
        $bea = $this->user('bea@example.org', 'editor');
        $connection->update('users', ['created_at' => '2026-01-01 10:00:00'], ['id' => $bea]);
        $backup = $connection->fetchAssociative('SELECT * FROM users WHERE id = ?', [$bea]);
        self::assertIsArray($backup);
        $this->erasures()->eraseNow($bea, null, $this->now());
        $file = $storage->read(ErasureLog::FILE);
        self::assertStringNotContainsString('bea@example.org', $file);
        $command = $this->command(ReapplyErasuresCommand::class);
        self::assertSame(['site:privacy:reapply-erasures', ['slug', 'from', 'include-uncertain']], [$command->name(), array_map(static fn ($parameter): string => $parameter->name, $command->parameters())]);
        self::assertStringContainsString('backup', $command->description());
        $run = fn (string $from = '', string ...$flags): array => $this->outputOf($command, [], ['from' => $from], array_values($flags));
        /** @param array<string, string> $changes */
        $restore = function (array $changes = []) use ($connection, $backup, $bea, $container): void {
            $row = [];
            foreach ($changes + $backup as $column => $value) {
                $row[(string) $column] = $value;
            }
            $connection->update('users', $row, ['id' => $bea]);
            $connection->executeStatement('DELETE FROM erasure_log');
            Services::get($container, AccountRoster::class)->reload($bea);
        };
        self::assertSame([0, 'Accounts deleted again: 0.'], $run());

        // The database is restored: the file in the storage says who to erase again.
        $restore();
        self::assertSame([0, 'Accounts deleted again: 1.'], $run());
        self::assertTrue($this->users()->find($bea)?->isFormerUser());
        self::assertSame(1, Row::int($connection->fetchOne('SELECT COUNT(*) FROM erasure_log')));

        // The storage is restored too: a copy of the file kept elsewhere says so.
        $restore();
        $storage->delete(ErasureLog::FILE);
        self::assertSame([0, 'Accounts deleted again: 0.'], $run());
        $copy = new TemporaryDirectory();
        $copy->write('erasures.jsonl', $file . "not json\n{\"user_id\":1,\"email_hash\":\"x\"}\n" . str_replace('"erased_at":"', '"erased_at":"nonsense', $file));
        self::assertSame(1, $run($copy->path . '/nope')[0]);
        self::assertSame([0, 'Accounts deleted again: 1.'], $run($copy->path . '/erasures.jsonl'));

        // Another address: the operator decides.
        $restore(['email' => 'bea.old@example.org']);
        [$code, $text] = $this->outputOf($command, [], [], []);
        self::assertSame(1, $code);
        self::assertStringContainsString(sprintf('Not deleted, because the email address differs or the key has changed: account %d.', $bea), $text);
        self::assertFalse($this->users()->find($bea)?->isFormerUser());
        self::assertSame([0, 'Accounts deleted again: 1.'], $run('', 'include-uncertain'));

        // Someone new who got the same number after the restore is left alone.
        $restore(['email' => 'zoe@example.org', 'created_at' => '2036-01-01 10:00:00']);
        self::assertSame([0, 'Accounts deleted again: 0.'], $run('', 'include-uncertain'));

        // The only admin of the restored site isn't erased.
        $restore();
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign($bea, $roles->findRole('admin') ?? throw new \LogicException('admin'));
        $connection->executeStatement("UPDATE users SET status = 'deactivated' WHERE email = 'ada@example.org'");
        Services::get($container, AccountRoster::class)->reload((int) $this->users()->findByEmail('ada@example.org')?->id());
        [$code, $text] = $this->outputOf($command, [], [], []);
        self::assertSame(1, $code);
        self::assertStringContainsString(sprintf('Not deleted, because no other admin can sign in: account %d.', $bea), $text);
        $copy->remove();
    }

    public function testAChangedKeyIsNoticed(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $tenant = $this->site->kernel->container();
        $report = new ErasureKeyReport(Services::get($tenant, SiteRepository::class), Services::get($tenant, SiteContainerFactory::class));
        $this->erasures()->eraseNow($bea, null, $this->now());
        self::assertSame([], $report->notes());
        Services::get($this->site->container(), Connection::class)->executeStatement("UPDATE erasure_log SET key_id = '0123456789abcdef'");
        self::assertStringContainsString('Site "demo" has 1 deleted account(s) recorded with another key.', implode("", new ErasureKeyReport(Services::get($tenant, SiteRepository::class), Services::get($tenant, SiteContainerFactory::class))->notes()));
        Services::get($this->site->container(), Connection::class)->executeStatement('DROP TABLE erasure_log');
        self::assertSame([], $report->notes());

        $site = $this->site->site();
        $own = new ErasureKey(TenantConfig::fromArray([], '/tmp/project', ['PRIVACY_ERASURE_KEY' => str_repeat('k', 32), 'APP_SECRET' => str_repeat('s', 32)]), $site);
        $derived = new ErasureKey(TenantConfig::fromArray([], '/tmp/project', ['APP_SECRET' => str_repeat('s', 32)]), $site);
        self::assertNotSame($own->id(), $derived->id());
        self::assertSame($own->hash('Ada@Example.org '), $own->hash('ada@example.org'));
        self::assertNotSame($own->hash('ada@example.org'), $derived->hash('ada@example.org'));
        try {
            new ErasureKey(TenantConfig::fromArray([], '/tmp/project'), $site)->id();
            self::fail('There is no key.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('APP_SECRET', $exception->getMessage());
        }
        $this->expectException(TenantConfigException::class);
        $this->expectExceptionMessage('PRIVACY_ERASURE_KEY is too short');
        TenantConfig::fromArray([], '/tmp/project', ['PRIVACY_ERASURE_KEY' => 'short']);
    }

    public function testAStorageOrMailServerThatFailsIsLoggedWithoutTheAddress(): void
    {
        $bea = $this->user('bea@example.org', 'editor');
        $container = $this->site->container();
        $logger = new RecordingLogger();
        $folder = new TemporaryDirectory();
        $folder->write('privacy', 'a file where the folder should be');
        new ErasureLog(Services::get($container, Connection::class), new Filesystem(new LocalFilesystemAdapter($folder->path)), Services::get($container, ErasureKey::class), $logger)->writeFile();
        $mail = new ErasureMail(new class () implements MailSender {
            public function send(Email $email): void
            {
                throw new \RuntimeException('No mail for bea@example.org.');
            }
        }, Services::get($container, TemplateRenderer::class), Services::get($container, ServerRequestFactoryInterface::class), Services::get($container, AccountPreferences::class), Services::get($container, Translations::class), $this->site->site(), $logger);
        $user = $this->users()->find($bea);
        self::assertNotNull($user);
        $mail->erased('bea@example.org', $mail->viewer($user));
        self::assertStringContainsString('The list of erased accounts could not be written', serialize($logger));
        self::assertStringContainsString('An email about deleting an account could not be sent', serialize($logger));
        self::assertStringNotContainsString('bea@example.org', serialize($logger));
        $folder->remove();
    }

    public function testAHalfFinishedSignInWithTheAddressEndsToo(): void
    {
        $this->user('ada@example.org', 'admin');
        $bea = $this->user('bea@example.org', 'editor');
        $connection = Services::get($this->site->container(), Connection::class);
        foreach (['{"auth.pending":"bea@example.org"}' => null, sprintf('{"auth.user_id":%d,"x":1}', $bea) => null, '{"auth.pending":"other@example.org"}' => null, sprintf('{"auth.user_id":%d0,"x":1}', $bea) => null] as $data => $user) {
            $connection->insert('session', ['id_hash' => hash('sha256', $data), 'data' => $data, 'last_seen_at' => '2026-11-01 10:00:00', 'expires_at' => '2036-11-01 10:00:00', 'user_id' => $user]);
        }
        $this->erasures()->eraseNow($bea, null, $this->now());
        self::assertSame(2, Row::int($connection->fetchOne('SELECT COUNT(*) FROM session')), 'only those of other people stay');
        $data = new ErasureLogData();
        self::assertSame([ErasureLogData::KEY, [], true], [$data->describe()->key, [...$data->export(new UserRef($bea, 'bea@example.org'))], $data->erase(new UserRef($bea, 'bea@example.org'))->isEmpty()]);
    }

    private function erasures(): Erasures
    {
        return Services::get($this->site->container(), Erasures::class);
    }

    private function users(): UserRepository
    {
        return Services::get($this->site->container(), UserRepository::class);
    }

    private function now(): DateTimeImmutable
    {
        return Services::get($this->site->container(), ClockInterface::class)->now();
    }

    /**
     * @param class-string<Command> $class
     */
    private function command(string $class): Command
    {
        $tenant = $this->site->kernel->container();

        return new $class(Services::get($tenant, SiteRepository::class), Services::get($tenant, SiteContainerFactory::class));
    }

    /**
     * @param array<string, string> $arguments
     * @param array<string, string> $options
     * @param list<string>          $flags
     *
     * @return array{int, string} the exit code and what was printed
     */
    private function outputOf(Command $command, array $arguments, array $options, array $flags): array
    {
        $output = new RecordingOutput();

        return [$command->run(new ArrayCommandInput(['slug' => 'demo'] + $arguments, $options, $flags), $output), implode("\n", [...$output->lines, ...$output->errors])];
    }

    /**
     * @return array{string, int|null} the newest entry about erasing: what and who
     */
    private function lastAudit(): array
    {
        foreach (Services::get($this->site->container(), AuditLog::class)->find(new AuditFilter(), 10) as $entry) {
            if (str_starts_with($entry->action, 'privacy.')) {
                return [$entry->action, $entry->actorId];
            }
        }

        return ['', null];
    }

    private function user(string $email, string $role): int
    {
        $user = new User($email, 'Ada', 'Lovelace', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $this->users()->save($user);
        $roles = Services::get($this->site->container(), RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));

        return (int) $user->id();
    }

    private function signIn(string $email): Browser
    {
        $browser = new Browser($this->site->kernel, 'http://example.org');
        self::assertSame(303, $browser->submit('/login', ['email' => $email, 'password' => self::PASSWORD])->getStatusCode());

        return $browser;
    }
}
