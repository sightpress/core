<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Command;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Privacy\Erasure\ErasureRefused;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * `site:user:erase <site> <email> [--now|--cancel]` (GD-4): the same as *Delete this account*, and cancelling it. Prints
 * the account's number, never the address.
 */
final readonly class EraseUserCommand extends SitePrivacyCommand
{
    public function name(): string
    {
        return 'site:user:erase';
    }

    public function description(): string
    {
        return 'Deletes an account of a site after the waiting time, or at once. What the person wrote stays, under "Former user".';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('slug', 'Slug of the site:', required: true),
            new CommandParameter('email', 'Email address of the account:', required: true),
            new CommandParameter('now', 'Delete it at once. This can\'t be undone.', CommandParameterType::Flag),
            new CommandParameter('cancel', 'Cancel a deletion that is waiting.', CommandParameterType::Flag),
        ];
    }

    protected function work(Site $site, ContainerInterface $services, CommandInput $input, CommandOutput $output): int
    {
        $account = Services::get($services, Accounts::class)->findAccountByEmail(trim((string) $input->argument('email')));
        $id = $account?->id();
        if ($account === null || $id === null || $account->isFormerUser()) {
            $output->error(sprintf('The site "%s" has no account with that email address.', $site->slug));

            return self::FAILURE;
        }
        $erasures = Services::get($services, Erasures::class);
        $now = Services::get($services, ClockInterface::class)->now();
        if ($input->flag('cancel')) {
            $cancelled = $erasures->cancel($id, null, $now);
            $output->line($cancelled ? sprintf('Account %d won\'t be deleted.', $id) : sprintf('Account %d wasn\'t waiting to be deleted.', $id));

            return self::SUCCESS;
        }
        try {
            if (!$input->flag('now')) {
                $request = $erasures->schedule($id, null, $now);
                $output->line(sprintf('Account %d can\'t sign in any more and will be deleted by schedule:run from %s UTC. Cancel it with --cancel.', $id, $request?->dueAt->format('Y-m-d H:i')));

                return self::SUCCESS;
            }
            if (!$erasures->eraseNow($id, null, $now)) {
                $output->error(sprintf('Account %d couldn\'t be deleted now. schedule:run tries again within an hour; the log says what failed.', $id));

                return self::FAILURE;
            }
        } catch (ErasureRefused $refused) {
            $output->error($refused->getMessage());

            return self::FAILURE;
        }
        $output->line(sprintf('Account %d is deleted. What the person wrote stays, under "Former user".', $id));

        return self::SUCCESS;
    }
}
