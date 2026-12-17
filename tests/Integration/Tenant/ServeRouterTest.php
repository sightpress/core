<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Tenant;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Upload\EnvLimits;
use SightPress\Core\Tenant\Serve\ServeCommand;
use SightPress\Core\Tests\Support\TemporaryDirectory;

/**
 * `serve`'s router in PHP's real built-in server, started the way {@see ServeCommand} starts it (H-3.3): files in
 * public/ are sent, everything else reaches index.php, and dotfiles, other PHP files and the project's private
 * folders get a 404 without reaching it.
 */
#[CoversNothing]
final class ServeRouterTest extends TestCase
{
    private TemporaryDirectory $project;

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        $this->project = new TemporaryDirectory();
        $this->project->write('public/index.php', '<?php echo "app ", $_SERVER["REQUEST_URI"], " ", $_SERVER["SCRIPT_NAME"], " ", ini_get("upload_max_filesize"), " ", ini_get("post_max_size"), " ", count($_FILES);');
        $this->project->write('public/themes/default/site.css', 'body { color: black; }');
        $this->project->write('public/.env', 'APP_SECRET=leaked');
        $this->project->write('public/.well-known/security.txt', 'Contact: mailto:security@example.org');
        $this->project->write('public/info.php', '<?php phpinfo();');
        $this->project->write('public/sites/demo.sqlite', 'database');
        $this->project->write('outside.txt', 'outside public');
        symlink($this->project->path . '/outside.txt', $this->project->path . '/public/linked.txt');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $this->port = (int) substr((string) stream_socket_get_name($socket, false), strlen('127.0.0.1:'));
        fclose($socket);

        $command = [PHP_BINARY];
        foreach (EnvLimits::fromEnvironment(['UPLOAD_MAX_SIZE' => '2M'])->phpIni() as $setting => $value) {
            array_push($command, '-d', $setting . '=' . $value);
        }
        array_push($command, '-S', '127.0.0.1:' . $this->port, '-t', $this->project->path . '/public', (string) realpath(ServeCommand::ROUTER));
        $server = proc_open($command, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertNotFalse($server);
        $this->server = $server;
        for ($try = 0; $try < 100; ++$try) {
            $connection = @fsockopen('127.0.0.1', $this->port);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }
        self::fail('The built-in server did not start.');
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->project->remove();
    }

    public function testServesFilesAndTheAppAndRefusesTheRest(): void
    {
        self::assertSame([200, 'app / /index.php 2M 8M 0'], $this->get('/'));
        self::assertSame([200, 'app /en/about?x=1 /index.php 2M 8M 0'], $this->get('/en/about?x=1'));
        self::assertSame([200, 'app /index.php /index.php 2M 8M 0'], $this->get('/index.php'));
        self::assertSame([200, 'body { color: black; }'], $this->get('/themes/default/site.css'));
        self::assertSame([200, 'Contact: mailto:security@example.org'], $this->get('/.well-known/security.txt'));
        self::assertSame([200, 'app /.well-known/sightpress-health /index.php 2M 8M 0'], $this->get('/.well-known/sightpress-health'), 'no file: the app answers');

        foreach (['/.env', '/%2eenv', '/themes/.env', '/info.php', '/sites/demo.sqlite', '/config/sites.php', '/vendor/autoload.php', '/var/log/app.log', '/linked.txt', '/themes/../../outside.txt'] as $refused) {
            self::assertSame([404, "Not found.\n"], $this->get($refused), $refused);
        }
    }

    public function testUploadsUpToTheConfiguredLimitReachTheApp(): void
    {
        $boundary = 'sightpress';
        $body = sprintf("--%s\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n%s\r\n--%s--\r\n", $boundary, str_repeat('a', 1_900_000), $boundary);
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: multipart/form-data; boundary=' . $boundary, 'content' => $body, 'ignore_errors' => true]]);
        self::assertSame('app /upload /index.php 2M 8M 1', file_get_contents(sprintf('http://127.0.0.1:%d/upload', $this->port), false, $context));
    }

    /**
     * @return array{int, string}
     */
    private function get(string $path): array
    {
        $body = (string) file_get_contents(sprintf('http://127.0.0.1:%d%s', $this->port, $path), false, stream_context_create(['http' => ['ignore_errors' => true]]));
        preg_match('/^HTTP\/\S+ (\d{3})/', (http_get_last_response_headers() ?? [''])[0], $status);

        return [(int) ($status[1] ?? 0), $body];
    }
}
