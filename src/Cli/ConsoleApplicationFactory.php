<?php

declare(strict_types=1);

namespace SightPress\Core\Cli;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Infrastructure\Logging\PersonalDataScrubber;
use SightPress\Core\Module\ModuleException;
use SightPress\Core\Module\ModuleRegistry;
use Symfony\Component\Console\Application;

/**
 * Builds the `bin/sightpress` console with every command the modules registered. Outside debug mode, failures and
 * errors are shown with personal data masked; they are always logged masked ({@see Console}, H-1.8).
 */
final readonly class ConsoleApplicationFactory
{
    private PersonalDataScrubber $scrubber;

    public function __construct(
        private ContainerInterface $container,
        private ModuleRegistry $registry,
        private ?LoggerInterface $logger = null,
        private bool $debug = false,
        ?PersonalDataScrubber $scrubber = null,
    ) {
        $this->scrubber = $scrubber ?? new PersonalDataScrubber();
    }

    public function create(string $version = 'UNKNOWN'): Application
    {
        $application = new Console($version, $this->scrubber, $this->logger, $this->debug);

        $names = [];
        foreach ($this->registry->commands() as $registered) {
            $command = Services::get($this->container, $registered->item);
            $name = $command->name();
            if (isset($names[$name])) {
                throw new ModuleException(sprintf(
                    'Command "%s" is registered twice: by module "%s" and by module "%s".',
                    $name,
                    $names[$name],
                    $registered->module,
                ));
            }
            $names[$name] = $registered->module;
            $application->addCommand(new ModuleCommand($command, $this->scrubber, !$this->debug));
        }

        return $application;
    }
}
