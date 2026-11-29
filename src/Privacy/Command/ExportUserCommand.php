<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Command;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Privacy\Export\DataExports;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * `site:user:export <site> <email> [--output=]` (GD-3): writes the ZIP of *Download your data* for one account at
 * once. Prints the file's path, never the data or the address. Audited, with the command line as the actor.
 */
final readonly class ExportUserCommand extends SitePrivacyCommand
{
    public function name(): string
    {
        return 'site:user:export';
    }

    public function description(): string
    {
        return 'Writes a ZIP with everything a site keeps about one account (the same as Download your data).';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('slug', 'Slug of the site:', required: true),
            new CommandParameter('email', 'Email address of the account:', required: true),
            new CommandParameter('output', 'Where to write the ZIP file (default: <site>-account-<id>-data.zip in the current folder).', CommandParameterType::Option),
        ];
    }

    protected function work(Site $site, ContainerInterface $services, CommandInput $input, CommandOutput $output): int
    {
        $account = Services::get($services, Accounts::class)->findAccountByEmail(trim((string) $input->argument('email')));
        $id = $account?->id();
        if ($id === null) {
            $output->error(sprintf('The site "%s" has no account with that email address.', $site->slug));

            return self::FAILURE;
        }
        $zip = Services::get($services, DataExports::class)->buildNow($id, Services::get($services, ClockInterface::class)->now());
        $path = trim((string) $input->option('output'));
        $path = $path === '' ? sprintf('%s/%s-account-%d-data.zip', (($cwd = getcwd()) === false ? '.' : $cwd), $site->slug, $id) : $path;
        if ($zip === null || @file_put_contents($path, $zip) === false) {
            $output->error(sprintf('The file %s couldn\'t be written.', $path));

            return self::FAILURE;
        }
        @chmod($path, 0o600);
        $output->line(sprintf('Wrote the data of account %d to %s. It holds personal data: keep it safe and delete it when it has been sent.', $id, $path));

        return self::SUCCESS;
    }
}
