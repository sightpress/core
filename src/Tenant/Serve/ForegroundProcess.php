<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Serve;

use RuntimeException;

/**
 * Starts the program with this process's standard input, output and error, so its messages show as they come and
 * Ctrl+C in the terminal stops it (the terminal sends the signal to both), and waits for it.
 */
final readonly class ForegroundProcess implements ServerProcess
{
    public function run(array $command, array $environment): int
    {
        $process = @proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, $environment);
        if ($process === false) {
            throw new RuntimeException(sprintf('%s could not be started.', $command[0]));
        }

        return proc_close($process);
    }
}
