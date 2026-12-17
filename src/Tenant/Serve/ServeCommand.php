<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Serve;

use InvalidArgumentException;
use RuntimeException;
use SightPress\Core\Http\Upload\EnvLimits;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * `serve [--host=127.0.0.1] [--port=8000]` (H-3.3, ADR-0110): SightPress on this computer with PHP's built-in
 * server, for trying it, writing a theme or a module. Not for production, and it says so. The server serves the
 * project's `public/` folder through core's router ({@see ROUTER}), which refuses dotfiles, PHP files other than
 * `index.php` and the project's private folders, like the shipped nginx config.
 *
 * The server gets this process's environment plus the variables of the project's `.env` that the environment
 * doesn't set (a laptop has no Docker Compose to read it), `APP_ENV=dev` when neither sets it, four workers unless
 * `PHP_CLI_SERVER_WORKERS` says otherwise, and the upload and input limits of `.env` as `-d` settings
 * ({@see EnvLimits}). It runs until Ctrl+C.
 */
final readonly class ServeCommand implements Command
{
    public const string ROUTER = __DIR__ . '/../../../resources/serve/router.php';

    public const string DEFAULT_HOST = '127.0.0.1';

    public const int DEFAULT_PORT = 8000;

    public function __construct(
        private TenantConfig $config,
        private ServerProcess $process = new ForegroundProcess(),
    ) {
    }

    public function name(): string
    {
        return 'serve';
    }

    public function description(): string
    {
        return 'Runs SightPress on this computer with PHP\'s built-in server, for trying it. Not for production.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('host', sprintf('The address to listen on (default %s, this computer only).', self::DEFAULT_HOST), CommandParameterType::Option),
            new CommandParameter('port', sprintf('The port to listen on (default %d).', self::DEFAULT_PORT), CommandParameterType::Option),
        ];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $host = trim((string) $input->option('host'));
        $host = $host === '' ? self::DEFAULT_HOST : $host;
        $port = trim((string) $input->option('port'));
        $port = $port === '' ? (string) self::DEFAULT_PORT : $port;
        if (preg_match('/^[A-Za-z0-9.:\-]+$/', $host) !== 1) {
            $output->error(sprintf('"%s" is not an address to listen on. Use one such as 127.0.0.1 or localhost.', $host));

            return self::INVALID;
        }
        if (preg_match('/^[0-9]{1,5}$/', $port) !== 1 || (int) $port < 1 || (int) $port > 65535) {
            $output->error(sprintf('"%s" is not a port. Use a number from 1 to 65535, such as 8000.', $port));

            return self::INVALID;
        }
        $public = rtrim($this->config->projectDir, '/') . '/public';
        if (!is_file($public . '/index.php')) {
            $output->error(sprintf('There is no %s/index.php. Run serve from a SightPress project, such as one made with composer create-project sightpress/skeleton.', $public));

            return self::FAILURE;
        }

        $environment = getenv() + DotEnvFile::read(rtrim($this->config->projectDir, '/') . '/.env');
        try {
            $limits = EnvLimits::fromEnvironment($environment);
            $environmentName = Environment::fromValue(trim($environment['APP_ENV'] ?? '') === '' ? 'dev' : $environment['APP_ENV']);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $output->error($exception->getMessage() . ' Correct it in .env.');

            return self::INVALID;
        }
        $environment['APP_ENV'] ??= '';
        if (trim($environment['APP_ENV']) === '') {
            $environment['APP_ENV'] = Environment::Dev->value;
        }
        $environment['PHP_CLI_SERVER_WORKERS'] ??= '4';

        $address = str_contains($host, ':') ? sprintf('[%s]:%s', $host, $port) : sprintf('%s:%s', $host, $port);
        $socket = @stream_socket_server('tcp://' . $address);
        if ($socket === false) {
            $output->error(sprintf('SightPress can\'t listen on %s: the port is in use or the address isn\'t on this computer. Try another port, for example --port=%d.', $address, (int) $port === 65535 ? 8001 : (int) $port + 1));

            return self::FAILURE;
        }
        fclose($socket);

        $output->line(sprintf('SightPress is running at http://%s/', $address));
        $output->line('This is PHP\'s built-in server, for trying SightPress on this computer. It is not for production: to put SightPress on a server, follow the guide "Run SightPress on a server".');
        if ($environmentName->isProduction()) {
            $output->line('Warning: APP_ENV is production. The built-in server is still not safe for visitors.');
        }
        if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            $output->line(sprintf('Warning: listening on %s, so other devices on your network can open it too.', $host));
        }
        if (trim($environment['APP_SECRET'] ?? '') === '') {
            $output->line('Note: APP_SECRET is empty in .env. Set it before you create a site (.env.example says how).');
        }
        $output->line(sprintf(
            'Uploads: files up to %s, forms up to %s (UPLOAD_MAX_SIZE and INPUT_MAX_SIZE in .env).',
            $limits->uploadMaxSize,
            $limits->bodyLimit,
        ));
        $output->line('Scheduled pages are published when the scheduler runs: in a second terminal, run bin/sightpress schedule:run (once a minute while you need it).');
        $output->line('Press Ctrl+C to stop.');

        $command = [PHP_BINARY];
        foreach ($limits->phpIni() as $setting => $value) {
            $command[] = '-d';
            $command[] = $setting . '=' . $value;
        }
        array_push($command, '-S', $address, '-t', $public, (string) realpath(self::ROUTER));

        try {
            return $this->process->run($command, $environment) === 0 ? self::SUCCESS : self::FAILURE;
        } catch (RuntimeException $exception) {
            $output->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
