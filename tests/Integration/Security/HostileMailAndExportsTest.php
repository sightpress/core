<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Security;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Contact\ContactForm;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Page\Workflow\ReviewRequestMailer;
use SightPress\Core\People\Http\InviteHandler;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleName;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Canary;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Event\PageTransitioned;

/**
 * H-1.5: the canary in what becomes an email header or a spreadsheet cell — a contact form's name, message and
 * subject, a person's name in the emails sent to them, invitations and review requests named by people and pages, and audit log lines with their actor's name in the CSV
 * download. No payload adds a header or a line to an email, and no CSV cell starts like a formula.
 */
#[CoversNothing]
final class HostileMailAndExportsTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private static ?KernelSite $site = null;

    private static RecordingMail $mail;

    private static int $people = 0;

    public static function setUpBeforeClass(): void
    {
        self::$site = new KernelSite('hostile_mail');
        self::$mail = new RecordingMail();
        $tenant = self::$site->kernel->container();
        \assert($tenant instanceof \DI\Container);
        $tenant->set(MailSender::class, self::$mail);
        Services::get($tenant, SiteContainerFactory::class)->evict('demo');
        $container = self::container();
        $editor = Services::get($container, PageEditor::class);
        $now = new DateTimeImmutable();
        $editor->create('en-GB', new PageContent('Home', 'home'))->changeState(PageState::Published, $now);
        $editor->create('en-GB', new PageContent('Contact', 'contact', null, null, [['type' => 'contact_form', 'version' => 1, 'data' => ['recipient' => 'office@example.org']]]))->changeState(PageState::Published, $now);
        Services::get($container, PageRepository::class)->flush();
        self::user('admin@example.org', 'Ada', RoleName::ADMIN);
    }

    protected function setUp(): void
    {
        self::$site?->forgetRateLimits();
    }

    public static function tearDownAfterClass(): void
    {
        self::$site?->remove();
        self::$site = null;
    }

    #[DataProviderExternal(Canary::class, 'everything')]
    public function testEmailsBuiltFromWhatPeopleTypedHaveOnlyTheirOwnHeaders(string $value): void
    {
        self::$mail->sent = [];
        $container = self::container();
        $pages = Services::get($container, PageRepository::class);
        foreach ($pages->all() as $page) {
            if ($page->translation('en-GB')?->slug() === 'contact') {
                $data = ['recipient' => 'office@example.org', 'subject' => mb_substr((string) preg_replace('/\s+/u', ' ', mb_scrub($value)), 0, 100)];
                try {
                    Services::get($container, PageEditor::class)->save($page, 'en-GB', new PageContent('Contact', 'contact', null, null, [['type' => 'contact_form', 'version' => 1, 'data' => $data]]));
                } catch (\SightPress\Core\Block\Contract\InvalidBlocks) {
                    // A subject the block refuses keeps the default one.
                }
            }
        }
        $pages->flush();

        ++self::$people;
        $visitor = new Browser(self::site()->kernel, 'https://example.org', '198.51.100.' . self::$people);
        $page = (string) $visitor->request('GET', '/contact')->getBody();
        Canary::assertSafeHtml($page, '/contact');
        preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', $page, $hidden, PREG_SET_ORDER);
        $fields = [ContactForm::HONEYPOT => ''];
        foreach ($hidden as [, $name, $field]) {
            $fields[$name] = html_entity_decode($field);
        }
        $sent = $visitor->request('POST', '/contact-form', ['name' => mb_substr($value, 0, 100), 'email' => 'visitor@example.org', 'message' => mb_substr($value, 0, 5000)] + $fields);
        self::assertSame(303, $sent->getStatusCode(), (string) $sent->getBody());
        Canary::assertSafeHeaders($sent);
        Canary::assertSafeHtml((string) $visitor->request('GET', '/contact')->getBody(), '/contact after sending');

        $person = self::user(sprintf('person%d@example.org', self::$people), mb_substr($value, 0, 100), RoleName::MEMBER);
        $reset = new Browser(self::site()->kernel, 'https://example.org', '203.0.113.' . self::$people);
        self::assertSame(303, $reset->submit('/login/forgot', ['email' => $person->email()])->getStatusCode());

        self::assertNotSame([], self::$mail->sent);
        foreach (self::$mail->sent as $email) {
            Canary::assertSafeEmail($email);
            self::assertDoesNotMatchRegularExpression('/[\r\n]/', (string) $email->getSubject());
        }
    }

    /**
     * The emails whose subject is built from what people wrote: an invitation names the person who invited (their
     * name) and greets the person invited (the name typed for them); a review request names the page (its title), its
     * author, and goes to each reviewer by name. Neither adds a header, and the subject stays one line.
     */
    #[DataProviderExternal(Canary::class, 'everything')]
    public function testInvitationsAndReviewRequestsNamedByWhatPeopleWrote(string $value): void
    {
        self::$mail->sent = [];
        $name = mb_substr($value, 0, 100);
        ++self::$people;
        $inviter = self::user(sprintf('inviter%d@example.org', self::$people), $name, RoleName::ADMIN);
        $reviewer = self::user(sprintf('reviewer%d@example.org', self::$people), $name, RoleName::ADMIN);
        $author = self::user(sprintf('author%d@example.org', self::$people), $name, RoleName::EDITOR);

        $admin = new Browser(self::site()->kernel, 'https://example.org', '198.18.0.' . self::$people);
        self::assertSame(303, $admin->submit('/login', ['email' => $inviter->email(), 'password' => self::PASSWORD])->getStatusCode());
        $invited = $admin->submit(InviteHandler::PATH, ['email' => sprintf('invited%d@example.org', self::$people), 'role' => RoleName::MEMBER, 'first_name' => $name, 'last_name' => $name]);
        self::assertContains($invited->getStatusCode(), [303, 422], (string) $invited->getStatusCode());
        Canary::assertSafeHeaders($invited);
        Canary::assertSafeHtml((string) $invited->getBody(), 'the answer to the invitation');
        if ($invited->getStatusCode() === 422) {
            // A name the form refuses: invite with a plain one, so the inviter's name is still checked.
            self::assertSame(303, $admin->submit(InviteHandler::PATH, ['email' => sprintf('invited%d@example.org', self::$people), 'role' => RoleName::MEMBER, 'first_name' => 'Plain', 'last_name' => ''])->getStatusCode());
        }
        Canary::assertSafeHtml((string) $admin->request('GET', '/admin/users')->getBody(), '/admin/users');

        $container = self::container();
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($value))), 0, PageContent::TITLE_MAX_LENGTH);
        $page = Services::get($container, PageEditor::class)->create('en-GB', new PageContent($title === '' ? 'Untitled' : $title, 'review-' . self::$people));
        Services::get($container, PageRepository::class)->flush();
        Services::get($container, ReviewRequestMailer::class)(new PageTransitioned((int) $page->id(), 'submit', 'draft', 'in_review', (int) $author->id()));

        $subjects = array_map(static fn (\Symfony\Component\Mime\Email $email): string => (string) $email->getSubject(), self::$mail->sent);
        self::assertCount(1, array_filter($subjects, static fn (string $subject): bool => str_contains($subject, 'invited you')), implode(' | ', $subjects));
        self::assertGreaterThanOrEqual(2, count(array_filter($subjects, static fn (string $subject): bool => str_starts_with($subject, 'Please review'))), implode(' | ', $subjects));
        foreach (self::$mail->sent as $email) {
            Canary::assertSafeEmail($email);
            self::assertDoesNotMatchRegularExpression('/[\r\n]/', (string) $email->getSubject());
            foreach ($email->getTo() as $to) {
                self::assertDoesNotMatchRegularExpression('/[\r\n]/', $to->toString());
            }
            Canary::assertSafeHtml((string) $email->getHtmlBody(), 'the email to ' . $email->getTo()[0]->getAddress());
        }
        self::assertContains($reviewer->email(), array_merge(...array_map(static fn (\Symfony\Component\Mime\Email $email): array => array_map(static fn (\Symfony\Component\Mime\Address $to): string => $to->getAddress(), $email->getTo()), self::$mail->sent)));
    }

    #[DataProviderExternal(Canary::class, 'everything')]
    public function testTheAuditLogDownloadIsSafeInASpreadsheet(string $value): void
    {
        ++self::$people;
        $actor = self::user(sprintf('actor%d@example.org', self::$people), mb_substr($value, 0, 100), RoleName::EDITOR);
        Services::get(self::container(), AuditTrail::class)->record(new AuditRecord('acme.fuzzed', trim($value) === '' ? 'x' : $value, (int) $actor->id(), 'page', mb_substr($value, 0, 50), ['note' => $value]));

        $admin = new Browser(self::site()->kernel, 'https://example.org', '192.0.2.' . self::$people);
        self::assertSame(303, $admin->submit('/login', ['email' => 'admin@example.org', 'password' => self::PASSWORD])->getStatusCode());
        $csv = $admin->request('GET', '/admin/audit.csv');
        self::assertSame(200, $csv->getStatusCode());
        Canary::assertSafeHeaders($csv);
        Canary::assertSafeCsv((string) $csv->getBody(), 'the audit log');
        $log = $admin->request('GET', '/admin/audit');
        self::assertSame(200, $log->getStatusCode());
        Canary::assertSafeHtml((string) $log->getBody(), 'the audit log');
        $record = $admin->request('GET', '/admin/settings/privacy/record.csv');
        self::assertSame(200, $record->getStatusCode());
        Canary::assertSafeCsv((string) $record->getBody(), 'the record of processing');
    }

    private static function user(string $email, string $firstName, string $role): User
    {
        $container = self::container();
        $now = new DateTimeImmutable();
        $user = new User($email, trim($firstName) === '' ? 'Someone' : $firstName, 'Tester', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));

        return $user;
    }

    private static function site(): KernelSite
    {
        return self::$site ?? throw new \LogicException('No site');
    }

    private static function container(): ContainerInterface
    {
        return self::site()->container();
    }
}
