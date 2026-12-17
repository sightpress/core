<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Tenant\Serve;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SightPress\Core\Cli\CollectedOutput;
use SightPress\Core\Cli\GivenCommandInput;
use SightPress\Core\Http\Upload\EnvLimits;
use SightPress\Core\Tenant\Serve\DotEnvFile;
use SightPress\Core\Tenant\Serve\ForegroundProcess;
use SightPress\Core\Tenant\Serve\ServeCommand;
use SightPress\Core\Tenant\Serve\ServerProcess;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\Console\Command;

#[CoversClass(ServeCommand::class)]
#[CoversClass(ForegroundProcess::class)]
#[UsesClass(EnvLimits::class)]
#[UsesClass(DotEnvFile::class)]
#[UsesClass(GivenCommandInput::class)]
#[UsesClass(CollectedOutput::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Media')]
#[UsesNamespace('SightPress\Core\Http')]
final class ServeCommandTest extends TestCase
{
    /** The variables the tests change, kept to put back. */
    private const array VARIABLES = ['APP_ENV', 'APP_SECRET', 'UPLOAD_MAX_SIZE', 'INPUT_MAX_SIZE', 'PHP_CLI_SERVER_WORKERS'];

    private TemporaryDirectory $project;

    /** @var array<string, string|false> */
    private array $saved = [];

    /** @var list<array{list<string>, array<string, string>}> */
    private array $runs = [];

    private int $exitCode = 0;

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $this->project = new TemporaryDirectory();
        $this->project->write('public/index.php', '<?php');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->project->remove();
    }

    public function testStartsTheBuiltInServerWithTheRouterTheLimitsAndTheDotEnv(): void
    {
        $this->project->write('.env', "APP_SECRET=0123456789abcdef0123456789abcdef\nUPLOAD_MAX_SIZE=128M\nINPUT_MAX_SIZE=4M\n");
        putenv('INPUT_MAX_SIZE=200M');
        $port = self::freePort();

        $output = new CollectedOutput();
        self::assertSame(Command::SUCCESS, $this->command()->run(new GivenCommandInput(options: ['port' => (string) $port]), $output));

        self::assertSame([
            sprintf('SightPress is running at http://127.0.0.1:%d/', $port),
            'This is PHP\'s built-in server, for trying SightPress on this computer. It is not for production: to put SightPress on a server, follow the guide "Run SightPress on a server".',
            'Uploads: files up to 128M, forms up to 200M (UPLOAD_MAX_SIZE and INPUT_MAX_SIZE in .env).',
            'Scheduled pages are published when the scheduler runs: in a second terminal, run bin/sightpress schedule:run (once a minute while you need it).',
            'Press Ctrl+C to stop.',
        ], $output->lines);
        self::assertSame([], $output->errors);

        [$command, $environment] = $this->runs[0];
        self::assertSame([
            PHP_BINARY,
            '-d', 'upload_max_filesize=128M',
            '-d', 'post_max_size=200M',
            '-d', 'max_input_vars=5000',
            '-d', 'max_file_uploads=20',
            '-d', 'memory_limit=256M',
            '-d', 'max_input_time=300',
            '-S', '127.0.0.1:' . $port,
            '-t', $this->project->path . '/public',
            realpath(ServeCommand::ROUTER),
        ], $command);
        self::assertFileExists((string) realpath(ServeCommand::ROUTER));
        self::assertSame('dev', $environment['APP_ENV'], 'a laptop is dev unless .env says otherwise');
        self::assertSame('4', $environment['PHP_CLI_SERVER_WORKERS']);
        self::assertSame('200M', $environment['INPUT_MAX_SIZE'], 'the environment wins over .env');
        self::assertSame('0123456789abcdef0123456789abcdef', $environment['APP_SECRET']);
    }

    public function testWarnsAboutProductionAnOpenAddressAndAMissingSecret(): void
    {
        $this->project->write('.env', "APP_ENV=production\n");
        putenv('PHP_CLI_SERVER_WORKERS=1');
        $this->exitCode = 255;

        $output = new CollectedOutput();
        self::assertSame(Command::FAILURE, $this->command()->run(new GivenCommandInput(options: ['host' => '0.0.0.0', 'port' => (string) self::freePort()]), $output), 'the server stopped with an error');
        self::assertContains('Warning: APP_ENV is production. The built-in server is still not safe for visitors.', $output->lines);
        self::assertContains('Warning: listening on 0.0.0.0, so other devices on your network can open it too.', $output->lines);
        self::assertContains('Note: APP_SECRET is empty in .env. Set it before you create a site (.env.example says how).', $output->lines);
        self::assertSame('production', $this->runs[0][1]['APP_ENV']);
        self::assertSame('1', $this->runs[0][1]['PHP_CLI_SERVER_WORKERS']);
    }

    public function testRefusesWhatItCanNotServe(): void
    {
        $command = $this->command();
        $output = new CollectedOutput();
        self::assertSame(Command::INVALID, $command->run(new GivenCommandInput(options: ['host' => 'my host']), $output));
        self::assertSame(Command::INVALID, $command->run(new GivenCommandInput(options: ['port' => '70000']), $output));
        self::assertSame(Command::INVALID, $command->run(new GivenCommandInput(options: ['port' => '0']), $output));
        self::assertSame(Command::INVALID, $command->run(new GivenCommandInput(options: ['port' => 'http']), $output));

        $this->project->write('.env', "UPLOAD_MAX_SIZE=lots\n");
        self::assertSame(Command::INVALID, $command->run(new GivenCommandInput(), $output));
        $this->project->write('.env', "APP_ENV=live\n");
        self::assertSame(Command::INVALID, $command->run(new GivenCommandInput(), $output));
        self::assertSame([
            '"my host" is not an address to listen on. Use one such as 127.0.0.1 or localhost.',
            '"70000" is not a port. Use a number from 1 to 65535, such as 8000.',
            '"0" is not a port. Use a number from 1 to 65535, such as 8000.',
            '"http" is not a port. Use a number from 1 to 65535, such as 8000.',
            'UPLOAD_MAX_SIZE must be a size such as 64M or 1G, not "lots". Correct it in .env.',
            'APP_ENV is not valid ("live"): use production, staging, dev or test. Correct it in .env.',
        ], $output->errors);

        $empty = new TemporaryDirectory();
        try {
            $output = new CollectedOutput();
            self::assertSame(Command::FAILURE, new ServeCommand(TenantConfig::fromArray([], $empty->path), $this->recorder())->run(new GivenCommandInput(), $output));
            self::assertSame([sprintf('There is no %s/public/index.php. Run serve from a SightPress project, such as one made with composer create-project sightpress/skeleton.', $empty->path)], $output->errors);
        } finally {
            $empty->remove();
        }
        self::assertSame([], $this->runs);
    }

    public function testSaysWhenThePortIsTaken(): void
    {
        $taken = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($taken);
        $port = (int) substr((string) stream_socket_get_name($taken, false), strlen('127.0.0.1:'));
        try {
            $output = new CollectedOutput();
            self::assertSame(Command::FAILURE, $this->command()->run(new GivenCommandInput(options: ['port' => (string) $port]), $output));
            self::assertSame([sprintf('SightPress can\'t listen on 127.0.0.1:%d: the port is in use or the address isn\'t on this computer. Try another port, for example --port=%d.', $port, $port + 1)], $output->errors);

            $output = new CollectedOutput();
            self::assertSame(Command::FAILURE, $this->command()->run(new GivenCommandInput(options: ['host' => '192.0.2.1', 'port' => '65535']), $output), 'an address of another computer');
            self::assertStringEndsWith('Try another port, for example --port=8001.', $output->errors[0]);
        } finally {
            fclose($taken);
        }
        self::assertSame([], $this->runs);
    }

    public function testAnIpv6AddressGoesInBrackets(): void
    {
        $output = new CollectedOutput();
        $this->command()->run(new GivenCommandInput(options: ['host' => '::1', 'port' => (string) self::freePort()]), $output);
        $said = [...$output->lines, ...$output->errors];
        self::assertMatchesRegularExpression('/\[::1\]:\d+/', $said[0]);
    }

    public function testSaysWhenTheServerCanNotStart(): void
    {
        $failing = new class () implements ServerProcess {
            public function run(array $command, array $environment): int
            {
                throw new RuntimeException('php could not be started.');
            }
        };
        $output = new CollectedOutput();
        self::assertSame(Command::FAILURE, new ServeCommand(TenantConfig::fromArray([], $this->project->path), $failing)->run(new GivenCommandInput(options: ['port' => (string) self::freePort()]), $output));
        self::assertSame(['php could not be started.'], $output->errors);
    }

    public function testTheForegroundProcessReturnsTheExitCode(): void
    {
        self::assertSame(3, new ForegroundProcess()->run([PHP_BINARY, '-r', 'exit(3);'], ['PATH' => (string) getenv('PATH')]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/nonexistent/php could not be started.');
        new ForegroundProcess()->run(['/nonexistent/php'], []);
    }

    public function testTheDefaultProcessIsTheForegroundOne(): void
    {
        $command = new ServeCommand(TenantConfig::fromArray([], $this->project->path));
        self::assertSame('serve', $command->name());
        self::assertStringContainsString('Not for production', $command->description());
        self::assertSame(['host', 'port'], array_map(static fn ($parameter) => $parameter->name, $command->parameters()));
    }

    private function command(): ServeCommand
    {
        return new ServeCommand(TenantConfig::fromArray([], $this->project->path), $this->recorder());
    }

    private function recorder(): ServerProcess
    {
        $runs = &$this->runs;
        $exitCode = &$this->exitCode;

        return new class ($runs, $exitCode) implements ServerProcess {
            /**
             * @param list<array{list<string>, array<string, string>}> $runs
             */
            public function __construct(private array &$runs, private int &$exitCode)
            {
            }

            public function run(array $command, array $environment): int
            {
                $this->runs[] = [$command, $environment];

                return $this->exitCode;
            }
        };
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $port = (int) substr((string) stream_socket_get_name($socket, false), strlen('127.0.0.1:'));
        fclose($socket);

        return $port;
    }
}
