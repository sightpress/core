<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * A site for the upload fuzz tests (H-1.3), booted through the whole kernel: two contributors who upload (Cleo and
 * Dana), a member (Max) and a visitor who isn't signed in. After each hostile request it checks what the task asks
 * for: no server error, a refusal a person can read, nothing written outside the upload folder or the site's storage,
 * and no stored file that someone without media rights can open.
 */
final class UploadFuzzSite
{
    public const string PASSWORD = 'Correct horse battery staple 7!';

    /** Folders of the project the app may write to whatever is uploaded: caches, logs, sessions, the database. */
    private const array BOOKKEEPING = ['var/cache/', 'var/log/', 'var/sessions/', 'var/rate-limits/', 'var/db/'];

    /** Words that only a developer would understand, never in a message for the person uploading. */
    private const string TECHNICAL = '/exception|stack trace|sqlstate|uncaught|bad request|undefined|\bnull\b|\barray\b|errno|\.php:\d|#\d+ \//i';

    public readonly KernelSite $site;

    public readonly Browser $cleo;

    public readonly Browser $dana;

    public readonly Browser $max;

    public readonly Browser $guest;

    /** @var array<string, string> what the project folder held before the case, path => fingerprint */
    private array $before = [];

    /** @var list<string> */
    private array $tempBefore = [];

    /**
     * @param array<string, mixed> $demo registry settings of the site, such as `storage`
     */
    public function __construct(string $name, array $demo = [])
    {
        $this->site = new KernelSite($name, demo: $demo);
        $this->user('cleo@example.org', 'Cleo', 'contributor');
        $this->user('dana@example.org', 'Dana', 'contributor');
        $this->user('max@example.org', 'Max', 'member');
        $this->cleo = $this->signedIn('cleo@example.org');
        $this->dana = $this->signedIn('dana@example.org');
        $this->max = $this->signedIn('max@example.org');
        $this->guest = new Browser($this->site->kernel, 'http://example.org');
        $this->remember();
    }

    public function remove(): void
    {
        $this->site->remove();
    }

    /**
     * Forgets what the last case left, so one site serves a whole test class: booting a site per case is slow.
     */
    public function reset(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM media_upload');
        $connection->executeStatement('DELETE FROM media');
        // The rate limits too: one class sends far more than a person would in a minute. They are counted in the
        // site's database once rate limits are shared (ADR-0102), in the cache folder before.
        if ($connection->createSchemaManager()->tablesExist(['rate_limit'])) {
            $connection->executeStatement('DELETE FROM rate_limit');
        }
        foreach (['var/uploads/' . $this->site->site()->id, 'sites/' . $this->site->site()->id . '/media', 'var/cache/test/rate_limits'] as $folder) {
            self::empty($this->site->project->path() . '/' . $folder);
        }
        $this->remember();
    }

    /**
     * Sends a request the way the upload script does: the CSRF token in headers, any body as it is. Line breaks in
     * header values are dropped first, as every HTTP server refuses or folds them before PHP sees them.
     *
     * @param array<string, string> $headers
     */
    public function send(Browser $who, string $method, string $path, array $headers = [], ?string $body = null): ResponseInterface
    {
        $headers = array_map(static fn (string $value): string => str_replace(["\r", "\n", "\0"], '', $value), $headers);
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $headers += $this->csrf($who);
        }

        return $who->request($method, $path, [], $headers, [], $body);
    }

    /**
     * Notes what the project folder and the system's temporary folder hold, before a case.
     */
    public function remember(): void
    {
        $this->before = $this->files();
        $this->tempBefore = self::tempEntries();
    }

    /**
     * The answer to a hostile request is never a server error, and a refusal says what happened in words a person can
     * read: on the page the answer names, or on the error page itself.
     *
     * @param string $case what was sent, for the failure message
     */
    public function assertAnswered(ResponseInterface $response, Browser $who, string $case): void
    {
        $status = $response->getStatusCode();
        Assert::assertLessThan(500, $status, $case . ': ' . $status . ' ' . substr((string) $response->getBody(), 0, 500));
        Assert::assertStringNotContainsString('error', strtolower($this->errorLog()), $case . ': ' . $this->errorLog());
        if ($status < 400 || in_array($status, [409, 429, 460], true)) {
            return; // done, or "send this part again": nothing was refused
        }
        $location = $response->getHeaderLine('X-Media-Location');
        $data = str_contains($response->getHeaderLine('Content-Type'), 'json') ? json_decode((string) $response->getBody(), true) : null;
        if ($location === '' && is_array($data)) {
            $location = is_string($data['location'] ?? null) ? $data['location'] : '';
        }
        if ($location !== '') {
            Assert::assertStringStartsWith('/admin/media', $location, $case);
            $this->assertPlainError((string) $who->request('GET', $location)->getBody(), $case);

            return;
        }
        if (is_array($data) && is_string($data['detail'] ?? null)) {
            // An error page for a script (RFC 9457): its explanation is the sentence.
            $this->assertPlainError('<main><p>' . htmlspecialchars($data['detail']) . '</p></main>', $case);

            return;
        }
        if ((string) $response->getBody() === '' && ($response->hasHeader('Tus-Resumable') || in_array($status, [403, 404], true))
            || $status === 400 && $data === ['error' => 'bad request']) {
            // A bare protocol answer (a HEAD, a tus header or JSON no browser sends): the upload script never shows
            // it, it sends the file through the form instead or says it is trying again, both in plain words.
            Assert::assertContains($status, [400, 403, 404, 410, 412, 415], $case);

            return;
        }
        $this->assertPlainError((string) $response->getBody(), $case);
    }

    /**
     * After a POST of the classic form: the page it leads to shows the file, or says why it was refused.
     */
    public function assertClassicAnswered(ResponseInterface $response, Browser $who, string $case): void
    {
        Assert::assertLessThan(500, $response->getStatusCode(), $case);
        Assert::assertSame(303, $response->getStatusCode(), $case);
        $location = $response->getHeaderLine('Location');
        $page = $who->request('GET', $location);
        Assert::assertLessThan(500, $page->getStatusCode(), $case);
        if ($location === '/admin/media') {
            $this->assertPlainError((string) $page->getBody(), $case);
        } else {
            Assert::assertMatchesRegularExpression('#^/admin/media/\d+$#', $location, $case);
        }
        Assert::assertStringNotContainsString('error', strtolower($this->errorLog()), $case . ': ' . $this->errorLog());
    }

    /**
     * Since {@see remember()}, files were only written to the site's upload folder and its storage (and the app's own
     * caches, logs, sessions and database), and the system's temporary folder holds nothing new.
     */
    public function assertNothingWrittenOutside(string $case): void
    {
        $siteId = $this->site->site()->id;
        $allowed = ['var/uploads/' . $siteId . '/', 'sites/' . $siteId . '/', ...self::BOOKKEEPING];
        foreach ($this->files() as $path => $fingerprint) {
            if (($this->before[$path] ?? null) === $fingerprint || $this->isDatabase($path)) {
                continue;
            }
            $inside = array_filter($allowed, static fn (string $prefix): bool => str_starts_with($path, $prefix));
            Assert::assertNotSame([], $inside, $case . ': wrote ' . $path);
        }
        Assert::assertSame([], array_values(array_diff(self::tempEntries(), $this->tempBefore)), $case . ': left files in ' . sys_get_temp_dir());
        foreach (['', '/..', '/../..'] as $up) {
            $folder = $this->site->project->path() . $up;
            $appeared = glob($folder . '/{*.php,*.html,*.svg,*evil*,*pwned*}', GLOB_BRACE);
            Assert::assertSame([], is_array($appeared) ? $appeared : [], $case . ': a file appeared in ' . $folder);
        }
    }

    /**
     * No file of the library can be opened by someone without media rights: new files are never published.
     */
    public function assertNothingReachable(string $case): void
    {
        foreach ($this->connection()->fetchAllAssociative('SELECT storage_key, file_name, published FROM media') as $row) {
            $key = is_string($row['storage_key']) ? $row['storage_key'] : '';
            $name = is_string($row['file_name']) ? $row['file_name'] : '';
            Assert::assertEmpty($row['published'], $case);
            Assert::assertMatchesRegularExpression('/^[a-z0-9-]{1,80}\.[a-z0-9]{2,4}$/', $name, $case);
            foreach ([$this->guest, $this->max] as $who) {
                Assert::assertSame(404, $who->request('GET', '/media/' . $key . '/' . $name)->getStatusCode(), $case);
            }
            $served = $this->cleo->request('GET', '/media/' . $key . '/' . $name);
            Assert::assertSame('nosniff', $served->getHeaderLine('X-Content-Type-Options'), $case);
            Assert::assertStringContainsString('sandbox', $served->getHeaderLine('Content-Security-Policy'), $case);
            Assert::assertDoesNotMatchRegularExpression('#^(text/html|application/xhtml|image/svg|text/xml|application/xml|\w+/(x-)?(java|ecma)script)#i', $served->getHeaderLine('Content-Type'), $case);
        }
    }

    /**
     * Unfinished uploads waiting in the upload folder, by session id.
     *
     * @return list<string>
     */
    public function parts(): array
    {
        $parts = glob($this->site->project->path() . '/var/uploads/' . $this->site->site()->id . '/*.part');

        return is_array($parts) ? $parts : [];
    }

    public function connection(): Connection
    {
        return Services::get($this->site->container(), Connection::class);
    }

    public function count(string $table): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM ' . $table);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Checks a page shows a refusal a person can read: a sentence, not a code.
     */
    public function assertPlainError(string $page, string $case): void
    {
        $text = self::message($page);
        Assert::assertNotSame('', $text, $case . ': no message in ' . substr($page, 0, 2000));
        Assert::assertMatchesRegularExpression('/^\p{Lu}.*[.!?)]$/su', $text, $case . ': ' . $text);
        Assert::assertDoesNotMatchRegularExpression(self::TECHNICAL, $text, $case . ': ' . $text);
    }

    /**
     * The message of an error summary, or the explanation of an error page.
     */
    private static function message(string $page): string
    {
        if (preg_match('#<div[^>]*class="[^"]*error-summary[^"]*"[^>]*>(.*?)</div>#s', $page, $summary) === 1
            && preg_match_all('#<li>(.*?)</li>#s', $summary[1], $items) > 0) {
            return trim(html_entity_decode(strip_tags(implode(' ', $items[1])), ENT_QUOTES));
        }
        if (preg_match('#<main[^>]*>(.*?)</main>#s', $page, $main) === 1 && preg_match('#<p[^>]*>(.*?)</p>#s', $main[1], $paragraph) === 1) {
            return trim(html_entity_decode(strip_tags($paragraph[1]), ENT_QUOTES));
        }

        return '';
    }

    private function errorLog(): string
    {
        $lines = array_filter(explode("\n", $this->site->project->log()), static fn (string $line): bool => preg_match('/\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', $line) === 1);

        return implode("\n", $lines);
    }

    private static function empty(string $folder): void
    {
        if (!is_dir($folder)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
    }

    private function isDatabase(string $path): bool
    {
        return preg_match('/\.(sqlite|sqlite-journal|sqlite-wal|sqlite-shm|db)$/', $path) === 1;
    }

    /**
     * @return array<string, string> path relative to the project => size and change time
     */
    private function files(): array
    {
        $root = $this->site->project->path();
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = $file->getSize() . ':' . hash_file('xxh3', $file->getPathname());
            }
        }

        return $files;
    }

    /**
     * @return list<string> entries of the system's temporary folder, but test projects
     */
    private static function tempEntries(): array
    {
        $folder = sys_get_temp_dir();
        $entries = scandir($folder);
        // Only what this process's user could have written: on CI the folder is shared with Docker (runc-process* files).
        $user = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();

        return array_values(array_filter(
            is_array($entries) ? $entries : [],
            static fn (string $entry): bool => !str_starts_with($entry, 'sightpress-test-')
                && !str_starts_with($entry, '.')
                && @fileowner($folder . '/' . $entry) === $user,
        ));
    }

    private function signedIn(string $email): Browser
    {
        $browser = new Browser($this->site->kernel, 'http://example.org');
        $browser->submit('/login', ['email' => $email, 'password' => self::PASSWORD]);

        return $browser;
    }

    /**
     * @return array<string, string>
     */
    private function csrf(Browser $who): array
    {
        $page = (string) $who->request('GET', '/admin/media')->getBody();
        if (preg_match('/name="csrf_name" value="([^"]+)".*?name="csrf_value" value="([^"]+)"/s', $page, $token) !== 1) {
            return [];
        }

        return ['X-CSRF-Name' => html_entity_decode($token[1]), 'X-CSRF-Value' => html_entity_decode($token[2])];
    }

    private function user(string $email, string $first, string $role): void
    {
        $container = $this->site->container();
        $user = new User($email, $first, 'Tester', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new \LogicException($role));
    }
}
