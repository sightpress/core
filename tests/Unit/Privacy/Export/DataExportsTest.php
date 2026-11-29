<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Privacy\Export;

use DateTimeImmutable;
use DI\Container;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Core\User\Contract\AccountPreferences;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Infrastructure\Privacy\Row;
use SightPress\Core\Privacy\Command\ExportUserCommand;
use SightPress\Core\Privacy\Contract\PersonRefs;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Privacy\DataSetSummaries;
use SightPress\Core\Privacy\Export\DataExports;
use SightPress\Core\Privacy\Export\ExportBuilder;
use SightPress\Core\Privacy\Export\ExportJob;
use SightPress\Core\Privacy\Export\ExportReadyMail;
use SightPress\Core\Privacy\Http\DownloadHandler;
use SightPress\Core\Privacy\Http\UserDataHandler;
use SightPress\Core\Privacy\Http\YourDataHandler;
use SightPress\Core\Privacy\PrivacyRequest;
use SightPress\Core\Privacy\PrivacyRequests;
use SightPress\Core\Privacy\RequestData;
use SightPress\Core\Privacy\RetentionText;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Core\Tests\Support\ArrayCommandInput;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingMail;
use SightPress\Core\Tests\Support\RecordingOutput;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Console\Command;
use SightPress\Module\Privacy\UserRef;

/**
 * *Download your data* end to end (GD-3): asking, the next `schedule:run` building the ZIP, the email without a link,
 * the download for whoever asked only, the admin's Data screen, expiry and the command.
 */
#[CoversClass(DataExports::class)]
#[CoversClass(ExportBuilder::class)]
#[CoversClass(ExportJob::class)]
#[CoversClass(ExportReadyMail::class)]
#[CoversClass(PrivacyRequests::class)]
#[CoversClass(PrivacyRequest::class)]
#[CoversClass(PersonRefs::class)]
#[CoversClass(PrivacyText::class)]
#[CoversClass(DataSetSummaries::class)]
#[CoversClass(RetentionText::class)]
#[CoversClass(RequestData::class)]
#[CoversClass(YourDataHandler::class)]
#[CoversClass(DownloadHandler::class)]
#[CoversClass(UserDataHandler::class)]
#[CoversClass(ExportUserCommand::class)]
#[UsesNamespace('SightPress\Core')]
final class DataExportsTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    private RecordingMail $mail;

    protected function setUp(): void
    {
        $this->site = new KernelSite('data_exports');
        $tenant = $this->site->kernel->container();
        self::assertInstanceOf(Container::class, $tenant);
        $tenant->set(MailSender::class, $this->mail = new RecordingMail());
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testAPersonDownloadsTheirOwnDataAndNobodyElsesCan(): void
    {
        [$ada, $adaId] = $this->signedIn('ada@example.org', 'editor');
        [$bea] = $this->signedIn('bea@example.org', 'editor');
        $page = (string) $ada->request('GET', '/account/data')->getBody();
        self::assertStringContainsString('<h1>Your data</h1>', $page);
        self::assertStringContainsString('<h3>Your account</h3>', $page);
        self::assertStringContainsString('Kept while your account exists.', $page);
        self::assertStringContainsString('Kept for 24 months.', $page, 'the audit log, with the site\'s retention');
        self::assertStringContainsString('Messages sent with a contact form are sent by email and never stored on the site.', $page);
        self::assertStringContainsString('Ask for a download of your data', $page);
        self::assertStringContainsString('href="/account/data"', (string) $ada->request('GET', '/account')->getBody());

        $asked = $ada->submit('/account/data', []);
        self::assertSame([303, '/account/data#data-download-title'], [$asked->getStatusCode(), $asked->getHeaderLine('Location')]);
        Services::get($this->site->container(), DataExports::class)->request($adaId, $adaId, $this->now());
        self::assertCount(1, Services::get($this->site->container(), PrivacyRequests::class)->ofUser($adaId), 'one at a time');
        self::assertStringContainsString('We are preparing it.', (string) $ada->request('GET', '/account/data')->getBody());

        $due = new ScheduleDue($this->site->site(), $this->site->container(), $this->now());
        new ExportJob()($due);
        self::assertSame(['Downloads of data: 1 prepared, 0 failed, 0 deleted after 7 days.'], $due->lines());
        self::assertSame(['Your download from Demo is ready'], $this->mail->subjectsTo('ada@example.org'));
        self::assertStringNotContainsString('http', (string) $this->mail->sent[0]->getTextBody(), 'no link');

        $page = (string) $ada->request('GET', '/account/data')->getBody();
        self::assertSame(1, preg_match('#href="/account/data/download/(\d+)"#', $page, $link), $page);
        $download = $ada->request('GET', '/account/data/download/' . $link[1]);
        self::assertSame(['application/zip', 'private, no-store'], [$download->getHeaderLine('Content-Type'), $download->getHeaderLine('Cache-Control')]);
        $files = self::unzip((string) $download->getBody());
        $data = json_decode($files['data.json'], false, 32, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $data);
        /** @var array<string, array{records: list<array<string, mixed>>}> $sets */
        $sets = json_decode((string) json_encode($data->data), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('ada@example.org', $sets['user.account']['records'][0]['email'] ?? null);
        self::assertStringNotContainsString('bea@example.org', $files['data.json'], 'nobody else\'s data');
        self::assertStringContainsString('<h2 id="set-2">Your account</h2>', $files['data.html']);
        self::assertStringContainsString('<dd>ada@example.org</dd>', $files['data.html']);
        self::assertStringNotContainsString('<script', $files['data.html']);
        self::assertStringNotContainsString('<link', $files['data.html'], 'opens offline');

        self::assertSame(404, $bea->request('GET', '/account/data/download/' . $link[1])->getStatusCode(), 'another person\'s file');
        self::assertSame(404, $ada->request('GET', '/account/data/download/nope')->getStatusCode());
        self::assertSame(303, new Browser($this->site->kernel, 'http://example.org')->request('GET', '/account/data')->getStatusCode());

        $later = new ScheduleDue($this->site->site(), $this->site->container(), $this->now()->modify('+8 days'));
        new ExportJob()($later);
        self::assertSame(['Downloads of data: 0 prepared, 0 failed, 1 deleted after 7 days.'], $later->lines());
        $storage = Services::get($this->site->container(), FilesystemOperator::class);
        self::assertSame([], $storage->listContents(DataExports::DIRECTORY)->toArray(), 'the file is gone from storage');
        $audit = Services::get($this->site->container(), Connection::class)->fetchFirstColumn("SELECT event_action FROM audit_log WHERE event_action LIKE 'privacy.%' ORDER BY id");
        self::assertSame(['privacy.export_requested', 'privacy.exported', 'privacy.export_downloaded'], $audit);
    }

    public function testAnAdminPreparesADownloadForAnotherPersonAndTheCommandWritesOne(): void
    {
        [, $beaId] = $this->signedIn('bea@example.org', 'editor');
        [$ada] = $this->signedIn('ada@example.org', 'admin');
        [$editor] = $this->signedIn('cleo@example.org', 'editor');
        self::assertStringContainsString('/admin/users/' . $beaId . '/data', (string) $ada->request('GET', '/admin/users/' . $beaId)->getBody());
        self::assertSame(403, $editor->request('GET', '/admin/users/' . $beaId . '/data')->getStatusCode());
        self::assertSame(404, $ada->request('GET', '/admin/users/999/data')->getStatusCode());

        self::assertStringContainsString('<h1>Data of Ada</h1>', (string) $ada->request('GET', '/admin/users/' . $beaId . '/data')->getBody());
        $ada->submit('/admin/users/' . $beaId . '/data', []);
        new ExportJob()(new ScheduleDue($this->site->site(), $this->site->container(), $this->now()));
        self::assertStringContainsString('The download of an account’s data that you asked for on Demo is ready.', (string) $this->mail->sent[0]->getTextBody());
        $screen = (string) $ada->request('GET', '/admin/users/' . $beaId . '/data')->getBody();
        self::assertSame(1, preg_match('#href="/account/data/download/(\d+)"#', $screen, $link));
        self::assertStringContainsString('bea@example.org', (string) json_encode(self::unzip((string) $ada->request('GET', '/account/data/download/' . $link[1])->getBody())));

        $command = Services::get($this->site->kernel->container(), ExportUserCommand::class);
        $directory = new TemporaryDirectory();
        $output = new RecordingOutput();
        self::assertSame('site:user:export', $command->name());
        self::assertStringContainsString('ZIP', $command->description());
        self::assertCount(3, $command->parameters());
        self::assertSame(Command::SUCCESS, $command->run(new ArrayCommandInput(['slug' => 'demo', 'email' => 'bea@example.org'], ['output' => $directory->path . '/bea.zip']), $output));
        self::assertStringNotContainsString('bea@example.org', implode("\n", $output->lines));
        self::assertArrayHasKey('data.html', self::unzip((string) file_get_contents($directory->path . '/bea.zip')));
        self::assertSame(Command::FAILURE, $command->run(new ArrayCommandInput(['slug' => 'demo', 'email' => 'nobody@example.org']), $output = new RecordingOutput()));
        self::assertSame(['The site "demo" has no account with that email address.'], $output->errors);
        self::assertSame(Command::FAILURE, $command->run(new ArrayCommandInput(['slug' => 'demo', 'email' => 'bea@example.org'], ['output' => $directory->path . '/missing/folder/x.zip']), $output = new RecordingOutput()));
        self::assertStringStartsWith('The file ', $output->errors[0] ?? '');
        $directory->remove();
    }

    public function testARequestThatCantBeBuiltFailsAndTheRequestsAreErasedWithThePerson(): void
    {
        $container = $this->site->container();
        $requests = Services::get($container, PrivacyRequests::class);
        $exports = Services::get($container, DataExports::class);
        $gone = $requests->add(PrivacyRequest::EXPORT, 999, 999, $this->now());
        self::assertSame(['built' => 0, 'failed' => 1, 'deleted' => 0], $exports->runDue($this->now()));
        self::assertSame(PrivacyRequest::FAILED, $requests->find($gone->id)?->status);
        self::assertNull($exports->buildNow(999, $this->now()));
        self::assertNull($exports->download($gone->id, 999, $this->now()));

        $stuck = $requests->add(PrivacyRequest::EXPORT, 998, 998, $this->now());
        self::assertNotNull($requests->claim(PrivacyRequest::EXPORT, $this->now()));
        self::assertNull($requests->claim(PrivacyRequest::EXPORT, $this->now()), 'already taken');
        $requests->claim(PrivacyRequest::EXPORT, $this->now()->modify('+2 hours'));
        self::assertSame(PrivacyRequest::FAILED, $requests->find($stuck->id)?->status, 'a run that never finished is given up');
        self::assertTrue($requests->cancel($requests->add(PrivacyRequest::ERASURE, 998, null, $this->now(), $this->now()->modify('+7 days'))->id, $this->now()));

        [, $adaId] = $this->signedIn('ada@example.org', 'editor');
        $exports->request($adaId, $adaId, $this->now());
        $exports->runDue($this->now());
        $requests->add(PrivacyRequest::ERASURE, $adaId, $adaId, $this->now());
        $data = Services::get($container, RequestData::class);
        $ada = new UserRef($adaId, 'ada@example.org');
        self::assertSame('privacy.requests', $data->describe()->key);
        self::assertCount(2, iterator_to_array($data->export($ada), false));
        $erased = $data->erase($ada);
        self::assertSame([1, 1], [$erased->deleted, $erased->files]);
        self::assertSame([PrivacyRequest::ERASURE], array_map(static fn (PrivacyRequest $request): string => $request->kind, $requests->ofUser($adaId)), 'the erasure itself stays');
        self::assertSame(2, Row::int(Services::get($container, Connection::class)->fetchOne("SELECT COUNT(*) FROM privacy_request WHERE kind = 'export'")), 'other people\'s requests stay');
    }

    public function testStorageFailuresNeverLoseTrackOfAFile(): void
    {
        [, $id] = $this->signedIn('ada@example.org', 'editor');
        $container = $this->site->container();
        $requests = Services::get($container, PrivacyRequests::class);
        $exports = Services::get($container, DataExports::class);
        $folder = new TemporaryDirectory();
        mkdir($folder->path . '/' . DataExports::DIRECTORY, 0o755, true);
        $broken = fn (): DataExports => new DataExports($requests, Services::get($container, ExportBuilder::class), Services::get($container, PersonRefs::class), new Filesystem(new LocalFilesystemAdapter($folder->path)), Services::get($container, AuditTrail::class), Services::get($container, EventDispatcherInterface::class), Services::get($container, ExportReadyMail::class), Services::get($container, ServerRequestFactoryInterface::class), Services::get($container, AccountPreferences::class), $this->site->site());

        chmod($folder->path . '/' . DataExports::DIRECTORY, 0o555);
        $exports->request($id, $id, $this->now());
        self::assertSame(['built' => 0, 'failed' => 1, 'deleted' => 0], $broken()->runDue($this->now()), 'it can be asked for again');
        self::assertNull($requests->latest(PrivacyRequest::EXPORT, $id, null), 'nobody else asked');

        chmod($folder->path . '/' . DataExports::DIRECTORY, 0o755);
        $exports->request($id, $id, $this->now());
        self::assertSame(1, $broken()->runDue($this->now())['built']);
        $ready = $requests->latest(PrivacyRequest::EXPORT, $id, $id);
        self::assertNotNull($ready?->filePath);
        $file = $folder->path . '/' . $ready->filePath;
        self::assertNull($exports->download($ready->id, $id, $this->now()), 'a file that can\'t be read is not found');

        chmod(dirname($file), 0o555);
        self::assertSame(0, $broken()->runDue($this->now()->modify('+8 days'))['deleted'], 'not counted until it is gone');
        $data = new RequestData($requests, new Filesystem(new LocalFilesystemAdapter($folder->path)), Services::get($container, ClockInterface::class));
        self::assertSame(0, $data->erase(new UserRef($id, 'ada@example.org'))->files);
        self::assertFileExists($file);
        self::assertNotNull($requests->find($ready->id)?->filePath, 'the row still names the file');
        self::assertNull($broken()->download($ready->id, $id, $this->now()->modify('+1 second')), 'and nobody can open it');

        chmod(dirname($file), 0o755);
        self::assertSame(1, $broken()->runDue($this->now()->modify('+1 second'))['deleted']);
        self::assertFileDoesNotExist($file);
        Services::get($container, ExportReadyMail::class)->send(999, true);
        self::assertCount(1, $this->mail->sent, 'nobody to tell');
        $folder->remove();
    }

    private function now(): DateTimeImmutable
    {
        return Services::get($this->site->container(), ClockInterface::class)->now();
    }

    /**
     * @return array{Browser, int}
     */
    private function signedIn(string $email, string $role): array
    {
        $users = Services::get($this->site->container(), UserRepository::class);
        $user = new User($email, 'Ada', 'Lovelace', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $users->save($user);
        $roles = Services::get($this->site->container(), RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));
        $browser = new Browser($this->site->kernel, 'http://example.org');
        $signedIn = $browser->submit('/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(303, $signedIn->getStatusCode());

        return [$browser, (int) $user->id()];
    }

    /**
     * @return array<string, string>
     */
    private static function unzip(string $zip): array
    {
        $files = [];
        $at = 0;
        while (substr($zip, $at, 4) === pack('V', 0x04034b50)) {
            $header = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra', substr($zip, $at, 30));
            self::assertIsArray($header);
            $name = substr($zip, $at + 30, Row::int($header['name']));
            $files[$name] = (string) gzinflate(substr($zip, $at + 30 + Row::int($header['name']), Row::int($header['csize'])));
            $at += 30 + Row::int($header['name']) + Row::int($header['csize']);
        }

        return $files;
    }
}
