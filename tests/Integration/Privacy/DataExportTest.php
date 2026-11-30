<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Privacy\Row;
use SightPress\Core\Auth\Contract\VerificationChannel;
use SightPress\Core\Auth\Contract\VerificationPurpose;
use SightPress\Core\Auth\VerificationCodeStore;
use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Privacy\Export\DataExports;
use League\Flysystem\FilesystemOperator;
use SightPress\Core\Audit\AuditRecorder;
use SightPress\Module\Event\AccountChanged;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Sms\SmsNumberHash;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Sms\PhoneNumber;

/**
 * *Download your data* on the site's real database engine (GD-3, DB matrix): someone with data in every core table
 * gets every value back, and nobody else's: not another person's on the site, not those of an account with the same
 * email address on another site, and not those of whoever had their mobile number before.
 */
#[CoversNothing]
final class DataExportTest extends TestCase
{
    private const string EMAIL = 'ada@example.org';

    /** Data sets that hold nothing that can be found for one person (ADR-0075). */
    private const array NOTHING_TO_EXPORT = ['auth.throttle', 'privacy.erasures'];

    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('data_export', tenant: ['sms' => ['provider' => 'twilio', 'account' => 'AC' . str_repeat('0', 32), 'sender' => 'SightPress']], variables: ['SMS_API_KEY' => 'key'], otherSites: ['other' => 'other.example.org']);
        foreach (['demo', 'other'] as $slug) {
            foreach (['sms', 'assistant'] as $module) {
                Services::get($this->site->kernel->container(), SiteModules::class)->turnOn($this->site->site($slug), $module, null);
            }
            Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict($slug);
        }
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testEveryValueComesBackAndNobodyElses(): void
    {
        // Other accounts first on the other site, so the same account has another id there.
        $this->person('other', 'zed@example.org', 'zed', '+447700900201');
        $this->person('other', self::EMAIL, 'twin', '+447700900123');
        $ada = $this->person('demo', self::EMAIL, 'ada', '+447700900123');
        $bea = $this->person('demo', 'bea@example.org', 'bea', '+447700900202');
        $this->betweenThem($ada, $bea);

        [$json, $data] = $this->export($ada);

        $inventory = Services::get($this->site->container(), PersonalDataInventory::class);
        foreach (array_keys($inventory->providers()) as $key) {
            $records = $data[$key]['records'] ?? null;
            self::assertIsArray($records, $key);
            in_array($key, self::NOTHING_TO_EXPORT, true)
                ? self::assertSame([], $records, $key)
                : self::assertNotSame([], $records, $key . ' must have a canary in this test');
        }
        foreach (self::canaries('ada') as $canary) {
            self::assertStringContainsString($canary, $json, 'every value comes back');
        }
        self::assertStringContainsString('+447700900123', $json);
        self::assertStringContainsString('Their admin changed the role of ada.', $json, 'what others did to the account');
        self::assertStringContainsString('user.role_changed_by_me', $json, 'what the person did stays, without who it was about');
        foreach (['bea', 'twin', 'zed'] as $other) {
            self::assertStringNotContainsStringIgnoringCase($other, $json, 'nobody else’s data');
        }
    }

    /**
     * GD-4: after erasing, nothing of the person is in any table or file, also of features that are off.
     */
    public function testNothingOfThePersonIsLeftAfterErasing(): void
    {
        $ada = $this->person('demo', self::EMAIL, 'ada', '+447700900123');
        $bea = $this->person('demo', 'bea@example.org', 'bea', '+447700900202');
        $twin = $this->person('other', self::EMAIL, 'twin', '+447700900123');
        $this->betweenThem($ada, $bea);
        $services = $this->site->container();
        $connection = Services::get($services, Connection::class);
        Services::get($services, FilesystemOperator::class)->write('ada-avatar.svg', '<svg><title>ada-first</title></svg>');
        Services::get($services, DataExports::class)->request($ada, $ada, new DateTimeImmutable());
        Services::get($services, DataExports::class)->runDue(new DateTimeImmutable());
        $connection->update('users', ['status' => 'active'], ['id' => $bea]);
        Services::get($services, AuditRecorder::class)(new AccountChanged($ada, $bea, ['email']));
        $connection->insert('audit_log', ['occurred_at' => '2026-11-02 10:00:00', 'actor_id' => $bea, 'event_action' => 'acme.sent', 'entity_type' => 'event', 'summary' => 'Sent the ticket to ada@example.org.', 'details' => '{"to":"ada-first ada-last"}']);
        foreach (['sms', 'assistant'] as $module) {
            Services::get($this->site->kernel->container(), SiteModules::class)->turnOff($this->site->site(), $module, null);
        }
        Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
        $services = $this->site->container();
        $connection = Services::get($services, Connection::class);
        self::assertTrue(Services::get($services, Erasures::class)->eraseNow($ada, null, new DateTimeImmutable()));

        $left = '';
        foreach ($connection->createSchemaManager()->introspectTableNames() as $table) {
            $left .= serialize($connection->createQueryBuilder()->select('*')->from($table->getUnqualifiedName()->getValue())->fetchAllAssociative());
        }
        foreach (Services::get($services, FilesystemOperator::class)->listContents('', true) as $file) {
            $left .= $file->path() . ($file->isFile() ? Services::get($services, FilesystemOperator::class)->read($file->path()) : '');
        }
        // Page titles and files belong to the site, and what stays of the rest says nothing about who it was.
        foreach (['first', 'last', 'display', 'avatar.svg', 'lookup', 'invite', 'text', 'unowned-text', 'version'] as $field) {
            self::assertStringNotContainsString('ada-' . $field, $left, $field);
        }
        foreach ([self::EMAIL, '+447700900123', '7700900123'] as $value) {
            self::assertStringNotContainsString($value, $left);
        }
        self::assertStringContainsString('bea-first', $left, 'nobody else is touched');
        self::assertStringContainsString('bea-old-text', $left, 'a text of Bea’s to the number Ada has now');
        self::assertStringContainsString('ada-title', $left, 'what they wrote stays');
        self::assertSame($ada, Row::int($connection->fetchOne("SELECT author_id FROM pages p JOIN page_translations t ON t.page_id = p.id WHERE t.slug = 'ada'")));
        self::assertGreaterThan(0, Row::int($connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE actor_id = ?', [$ada])), 'the history stays');
        self::assertSame(self::EMAIL, Services::get($this->site->container('other'), Connection::class)->fetchOne('SELECT email FROM users WHERE id = ?', [$twin]), 'another site');
    }

    /**
     * Rows of one person that could reach the other's download.
     */
    private function betweenThem(int $ada, int $bea): void
    {
        $services = $this->site->container();
        $connection = Services::get($services, Connection::class);
        $audit = ['occurred_at' => '2026-11-02 10:00:00', 'entity_type' => 'user'];
        $connection->insert('audit_log', $audit + ['actor_id' => $ada, 'event_action' => 'user.role_changed_by_me', 'entity_id' => (string) $bea, 'summary' => 'Changed the role of Bea.', 'details' => '{"name":"Bea"}']);
        $connection->insert('audit_log', $audit + ['actor_id' => $bea, 'event_action' => 'user.role_changed', 'entity_id' => (string) $ada, 'summary' => 'Their admin changed the role of ada.']);
        // Bea had Ada's number before: the texts and codes sent to it then are Bea's.
        $this->text('demo', $bea, 'bea-old-text', '+447700900123');
        Services::get($services, VerificationCodeStore::class)->issue(VerificationPurpose::StepUp, VerificationChannel::Sms, '+447700900123', $bea);
        $connection->update('verification_code', ['channel' => 'bea-code'], ['account_id' => $bea, 'channel' => 'sms']);
    }

    private function text(string $slug, ?int $user, string $body, string $number): void
    {
        $services = $this->site->container($slug);
        Services::get($services, Connection::class)->insert('sms_message', [
            'created_at' => '2026-11-01 10:00:00', 'month' => '2026-11', 'purpose' => 'notification', 'to_masked' => 'm',
            'to_hash' => Services::get($services, SmsNumberHash::class)->of(new PhoneNumber($number)), 'user_id' => $user,
            'provider' => 'twilio', 'parts' => 1, 'status' => 'sent', 'body' => $body, 'updated_at' => '2026-11-01 10:00:00',
        ]);
    }

    /**
     * Someone with a row in every table that holds personal data, each value marked with who they are.
     */
    private function person(string $slug, string $email, string $tag, string $phone): int
    {
        $services = $this->site->container($slug);
        $connection = Services::get($services, Connection::class);
        $user = new User($email, $tag . '-first', $tag . '-last', 'Europe/London', new DateTimeImmutable('2026-11-01'));
        $user->setPasswordHash('not-a-real-hash', new DateTimeImmutable('2026-11-01'));
        $user->activate(new DateTimeImmutable('2026-11-01'));
        $users = Services::get($services, UserRepository::class);
        $users->save($user);
        $id = (int) $user->id();
        $users->confirmPhone($id, $phone, $tag . '-lookup');
        $roles = Services::get($services, RoleRepository::class);
        $roles->assign($id, $roles->findRole('editor') ?? throw new LogicException('No editor role.'));
        $at = '2026-11-01 10:00:00';
        $later = '2036-11-01 10:00:00';
        $hash = static fn (string $what): string => hash('sha256', $tag . $what);
        $connection->update('users', ['display_name' => $tag . '-display', 'avatar_path' => $tag . '-avatar.svg', 'avatar_kind' => 'generated', 'sms_consent_at' => $at], ['id' => $id]);
        $connection->insert('session', ['id_hash' => $hash('session'), 'data' => '', 'last_seen_at' => $at, 'expires_at' => $later, 'user_id' => $id]);
        $connection->insert('auth_remember_tokens', ['selector' => substr($hash('selector'), 0, 32), 'validator_hash' => $hash('validator'), 'user_id' => $id, 'expires_at' => $later]);
        $connection->insert('verification_code', ['purpose' => 'email_verify', 'channel' => 'email', 'account_id' => $id, 'target_hash' => $hash('target'), 'code_hash' => $hash('code'), 'attempts' => 0, 'created_at' => $at, 'expires_at' => $later]);
        $connection->insert('invitations', ['email' => $email, 'role' => 'editor', 'first_name' => $tag . '-invite', 'last_name' => 'X', 'created_at' => $at, 'expires_at' => $later]);
        $connection->insert('assistant_usage', ['used_at' => $at, 'month' => '2026-11', 'user_id' => $id, 'task' => $tag . '-task', 'provider' => 'p', 'model' => $tag . '-model', 'input_tokens' => 1, 'output_tokens' => 1, 'outcome' => 'ok']);
        $connection->insert('audit_log', ['occurred_at' => $at, 'actor_id' => $id, 'event_action' => 'page.rejected', 'entity_type' => 'page', 'entity_id' => '1', 'summary' => $tag . '-audit', 'details' => '{"comment":"' . $tag . '-detail"}']);
        $connection->insert('media', ['storage_key' => substr($hash('key'), 0, 32), 'checksum' => $hash('file'), 'kind' => 'document', 'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_name' => 'f', 'original_name' => $tag . '-file', 'size' => 1, 'variants' => '[]', 'alt' => '[]', 'caption' => '[]', 'uploaded_by' => $id, 'created_at' => $at, 'updated_at' => $at]);
        $connection->insert('media_upload', ['id' => substr($hash('upload'), 0, 32), 'user_id' => $id, 'file_name' => $tag . '-unfinished', 'total_bytes' => 2, 'received_bytes' => 1, 'created_at' => $at, 'updated_at' => $at]);
        $connection->insert('pages', ['sort_order' => 0, 'tree_path' => '/', 'depth' => 0, 'author_id' => $id, 'state' => 'draft', 'is_public' => false, 'layout' => 'default', 'created_at' => $at, 'updated_at' => $at], ['is_public' => Types::BOOLEAN]);
        $page = Row::int($connection->fetchOne('SELECT MAX(id) FROM pages WHERE author_id = ?', [$id]));
        $connection->insert('page_translations', ['page_id' => $page, 'locale' => 'en-GB', 'title' => $tag . '-title', 'slug' => $tag, 'url_path' => $tag, 'blocks' => '[]', 'updated_at' => $at]);
        $connection->insert('page_revisions', ['page_id' => $page, 'revision' => 1, 'saved_by' => $id, 'snapshot' => '[]', 'created_at' => $at]);
        $connection->insert('site_module', ['module_id' => $tag . '-feature', 'enabled' => false, 'changed_at' => $at, 'changed_by' => $id], ['enabled' => Types::BOOLEAN]);
        $connection->insert('privacy_request', ['kind' => 'export', 'user_id' => $id, 'requested_by' => $id, 'status' => 'ready', 'requested_at' => $at, 'due_at' => $at]);
        $connection->insert('consent_record', ['user_id' => $id, 'purpose' => 'sms.notifications', 'text_version' => $tag . '-version', 'given_at' => $at]);
        $this->text($slug, $id, $tag . '-text', $phone);
        $this->text($slug, null, $tag . '-unowned-text', $phone);

        return $id;
    }

    /**
     * @return list<string> every value of a person that identifies whose it is
     */
    private static function canaries(string $tag): array
    {
        return array_map(
            static fn (string $field): string => $tag . '-' . $field,
            ['first', 'last', 'display', 'avatar', 'lookup', 'invite', 'task', 'model', 'audit', 'detail', 'file', 'unfinished', 'title', 'feature', 'text', 'unowned-text', 'version'],
        );
    }

    /**
     * @return array{string, array<string, array{records: list<array<string, mixed>>}>} `data.json` as text, and its data sets
     */
    private function export(int $userId): array
    {
        $zip = Services::get($this->site->container(), DataExports::class)->buildNow($userId, new DateTimeImmutable());
        self::assertNotNull($zip);
        $header = unpack('Vsize/x4/vname/vextra', substr($zip, 18, 12));
        self::assertIsArray($header);
        $json = (string) gzinflate(substr($zip, 30 + Row::int($header['name']) + Row::int($header['extra']), Row::int($header['size'])));
        /** @var array{data: array<string, array{records: list<array<string, mixed>>}>} $file */
        $file = json_decode($json, true, 32, JSON_THROW_ON_ERROR);

        return [$json, $file['data']];
    }
}
