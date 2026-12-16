<?php

declare(strict_types=1);

namespace SightPress\Core\Cli;

use SightPress\Module\Console\CommandOutput;

/**
 * What a command run as a step of another one wrote, for that command to show as it sees fit (H-4.1).
 */
final class CollectedOutput implements CommandOutput
{
    /** @var list<string> */
    public private(set) array $lines = [];

    /** @var list<string> */
    public private(set) array $errors = [];

    public function line(string $text = ''): void
    {
        $this->lines[] = $text;
    }

    public function error(string $text): void
    {
        $this->errors[] = $text;
    }
}
