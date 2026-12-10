<?php

declare(strict_types=1);

namespace SightPress\Core\Cli;

use RuntimeException;
use Throwable;

/**
 * Stands in for an exception on the command line: its message with personal data masked, from the same place
 * (H-1.8). The class it stands in for is {@see $original}.
 */
final class MaskedException extends RuntimeException
{
    /**
     * @param class-string<Throwable> $original
     */
    public function __construct(public readonly string $original, string $message, Throwable $from, ?Throwable $previous)
    {
        parent::__construct($message, (int) $from->getCode(), $previous);
        $this->file = $from->getFile();
        $this->line = $from->getLine();
    }
}
