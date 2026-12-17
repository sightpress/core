<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Serve;

/**
 * Runs a program in the foreground, sharing this terminal, until it ends ({@see ServeCommand}).
 */
interface ServerProcess
{
    /**
     * @param non-empty-list<string> $command the program and its arguments
     * @param array<string, string> $environment its whole environment
     *
     * @return int its exit code
     */
    public function run(array $command, array $environment): int;
}
