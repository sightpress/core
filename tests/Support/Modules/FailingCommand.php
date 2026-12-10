<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Modules;

use LogicException;
use RuntimeException;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * A command for console tests (H-1.8): writes an error with the person it was given, then fails with an exception
 * (or, with `--error`, a PHP error) that names them.
 */
final class FailingCommand implements Command
{
    public function name(): string
    {
        return 'example:fail';
    }

    public function description(): string
    {
        return 'Fails with personal data in its messages.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('email', 'An email address.', CommandParameterType::Option),
            new CommandParameter('first-name', 'A first name.', CommandParameterType::Option),
            new CommandParameter('error', 'Fail with a PHP error.', CommandParameterType::Flag),
            new CommandParameter('plain', 'Fail without personal data.', CommandParameterType::Flag),
        ];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $person = sprintf('%s <%s>', (string) $input->option('first-name'), (string) $input->option('email'));
        $output->error('Could not reach ' . $person);
        if ($input->flag('plain')) {
            throw new RuntimeException('Nothing personal.');
        }
        if ($input->flag('error')) {
            throw new \TypeError('Wrong type for ' . $person);
        }

        throw new RuntimeException('Failed for ' . $person, 3, new LogicException('Caused by ' . $person, 0, new LogicException('Nothing personal.')));
    }
}
