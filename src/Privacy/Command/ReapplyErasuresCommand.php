<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Command;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Privacy\Erasure\ReapplyErasures;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * `site:privacy:reapply-erasures <site> [--from=] [--include-uncertain]` (GD-4): after a restored backup, deletes again
 * the accounts that had been deleted since it was made.
 */
final readonly class ReapplyErasuresCommand extends SitePrivacyCommand
{
    public function name(): string
    {
        return 'site:privacy:reapply-erasures';
    }

    public function description(): string
    {
        return 'After restoring a backup, deletes again the accounts that were deleted since it was made.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('slug', 'Slug of the site:', required: true),
            new CommandParameter('from', 'A copy of the site\'s privacy/erasures.jsonl, when its storage was restored from a backup too.', CommandParameterType::Option),
            new CommandParameter('include-uncertain', 'Also delete accounts whose email address differs from the deleted one\'s, or can\'t be compared.', CommandParameterType::Flag),
        ];
    }

    protected function work(Site $site, ContainerInterface $services, CommandInput $input, CommandOutput $output): int
    {
        $from = trim((string) $input->option('from'));
        $copy = $from === '' ? null : @file_get_contents($from);
        if ($copy === false) {
            $output->error(sprintf('The file %s couldn\'t be read.', $from));

            return self::FAILURE;
        }
        $result = Services::get($services, ReapplyErasures::class)->run($copy, $input->flag('include-uncertain'), Services::get($services, ClockInterface::class)->now());
        $output->line(sprintf('Accounts deleted again: %d.', count($result['erased'])));
        if ($result['uncertain'] !== []) {
            $output->error(sprintf('Not deleted, because the email address differs or the key has changed: account %s. Check them, then run this again with --include-uncertain.', implode(', ', $result['uncertain'])));
        }
        if ($result['refused'] !== []) {
            $output->error(sprintf('Not deleted, because no other admin can sign in: account %s. Make someone else an admin, then run this again.', implode(', ', $result['refused'])));
        }

        return $result['uncertain'] === [] && $result['refused'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
