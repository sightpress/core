<?php

declare(strict_types=1);

namespace SightPress\Core\Cli;

use Psr\Log\LoggerInterface;
use SightPress\Core\Infrastructure\Logging\PersonalDataScrubber;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The `bin/sightpress` console. A command that fails with an exception or an error is written to the log (where
 * personal data is always masked), and its message is shown with personal data masked too unless the tenant runs in
 * debug mode (H-1.8). A mistake in how the command was typed (an unknown option …) is shown, not logged.
 */
final class Console extends Application
{
    public function __construct(
        string $version,
        private readonly PersonalDataScrubber $scrubber,
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $debug = false,
    ) {
        parent::__construct('SightPress', $version);
        $this->setCatchErrors();
    }

    public function renderThrowable(Throwable $e, OutputInterface $output): void
    {
        if (!$e instanceof ExceptionInterface) {
            $this->logger?->error('A command failed: {class}: {message}', ['class' => $e::class, 'message' => $e->getMessage(), 'exception' => $e]);
        }

        parent::renderThrowable($this->debug ? $e : $this->masked($e), $output);
    }

    /**
     * The exception with personal data masked in its message and in the messages of the exceptions that caused it;
     * the exception itself when there is nothing to mask.
     */
    private function masked(Throwable $exception): Throwable
    {
        $changed = false;
        for ($each = $exception; $each !== null; $each = $each->getPrevious()) {
            $changed = $changed || $this->scrubber->scrub($each->getMessage()) !== $each->getMessage();
        }
        if (!$changed) {
            return $exception;
        }
        $previous = $exception->getPrevious();

        return new MaskedException(
            $exception::class,
            $this->scrubber->scrub($exception->getMessage()),
            $exception,
            $previous === null ? null : $this->masked($previous),
        );
    }
}
