<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use SightPress\Core\Cli\TakesPaths;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * Every `bin/sightpress` command, from the commands the modules register: one table per module, with each command's
 * arguments and options and the text `bin/sightpress help` shows.
 */
final readonly class Commands
{
    public function __construct(private Workspace $workspace)
    {
    }

    public function markdown(): string
    {
        $byModule = [];
        foreach ($this->workspace->registry()->commands() as $registered) {
            $command = Services::get($this->workspace->kernel->container(), $registered->item);
            if (!$command instanceof Command) {
                throw new ReferenceException(sprintf('%s is registered as a command but is not one.', $registered->item));
            }
            $byModule[$registered->module][$command->name()] = $command;
        }
        ksort($byModule);

        $html = '';
        foreach (Modules::sorted(array_keys($byModule)) as $module) {
            $commands = $byModule[$module];
            ksort($commands);
            $rows = [];
            foreach ($commands as $name => $command) {
                $rows[] = [
                    Html::code($name),
                    Html::text($command->description()),
                    Html::items($this->parameters($command)),
                ];
            }
            $html .= Html::table(
                sprintf('Commands of %s', Modules::title($module)),
                ['Command', 'What it does', 'Arguments and options'],
                $rows,
                ['', '', 'None'],
            ) . "\n";
        }

        return $html;
    }

    /**
     * @return list<string> HTML, one item per argument or option
     */
    private function parameters(Command $command): array
    {
        $items = [];
        foreach ($command->parameters() as $parameter) {
            $items[] = $this->parameter($parameter);
        }
        if ($command instanceof TakesPaths) {
            $items[] = Html::code('<' . TakesPaths::ARGUMENT . '>…') . ' (required): files or folders on this server.';
        }

        return $items;
    }

    private function parameter(CommandParameter $parameter): string
    {
        $name = match ($parameter->type) {
            CommandParameterType::Argument => '<' . $parameter->name . '>',
            CommandParameterType::Option => '--' . $parameter->name . '=',
            CommandParameterType::Flag => '--' . $parameter->name,
        };
        $notes = [];
        if ($parameter->required) {
            $notes[] = 'required';
        }
        if ($parameter->choices !== []) {
            $notes[] = 'one of ' . implode(', ', array_map(Html::code(...), $parameter->choices));
        }
        if (is_string($parameter->default) && $parameter->type !== CommandParameterType::Flag) {
            $notes[] = 'default ' . Html::code($parameter->default);
        }
        if ($parameter->secret) {
            $notes[] = 'not shown as you type';
        }

        return Html::code($name)
            . ($notes === [] ? '' : ' (' . implode('; ', $notes) . ')')
            . ': ' . Html::text(self::sentence($parameter->description));
    }

    /**
     * A parameter's description is the question the command asks ("Slug of the site:"); the reference shows it as a
     * sentence.
     */
    private static function sentence(string $description): string
    {
        $description = rtrim(trim($description), ':?');

        return lcfirst($description) . (str_ends_with($description, '.') ? '' : '.');
    }
}
