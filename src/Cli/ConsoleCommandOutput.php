<?php

declare(strict_types=1);

namespace SightPress\Core\Cli;

use SightPress\Core\Infrastructure\Logging\PersonalDataScrubber;
use SightPress\Module\Console\CommandOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Where a module command writes: plain lines, written as given (no markup is interpreted). With a scrubber (outside
 * debug mode), errors are written with personal data masked (H-1.8): they often hold the message of an exception,
 * and the command line's output usually ends up in a log (cron, the scheduler's container).
 */
final readonly class ConsoleCommandOutput implements CommandOutput
{
    public function __construct(private OutputInterface $output, private ?PersonalDataScrubber $scrubber = null)
    {
    }

    public function line(string $text = ''): void
    {
        $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
    }

    public function error(string $text): void
    {
        $output = $this->output instanceof ConsoleOutputInterface ? $this->output->getErrorOutput() : $this->output;
        $output->writeln($this->scrubber?->scrub($text) ?? $text, OutputInterface::OUTPUT_RAW);
    }
}
