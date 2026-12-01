<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Command;

use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Privacy\Policy\PolicyReview;
use SightPress\Core\Privacy\Policy\ProcessingRecord;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * `site:privacy:report <site> [--format=text|csv|json]` (GD-5): the record of processing, and with `text` whether the
 * Privacy Policy needs a review. In English, like every command.
 */
final readonly class PrivacyReportCommand extends SitePrivacyCommand
{
    private const string LOCALE = 'en-GB';

    private const array FORMATS = ['text', 'csv', 'json'];

    public function name(): string
    {
        return 'site:privacy:report';
    }

    public function description(): string
    {
        return 'Prints a site\'s record of processing: what it keeps about people, why, how long, and who else gets it.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('slug', 'Slug of the site:', required: true),
            new CommandParameter('format', 'text (default), csv or json.', CommandParameterType::Option),
        ];
    }

    protected function work(Site $site, ContainerInterface $services, CommandInput $input, CommandOutput $output): int
    {
        $format = trim((string) $input->option('format'));
        $format = $format === '' ? 'text' : $format;
        if (!in_array($format, self::FORMATS, true)) {
            $output->error(sprintf('There is no format "%s": use %s.', $format, implode(', ', self::FORMATS)));

            return self::FAILURE;
        }
        $record = Services::get($services, ProcessingRecord::class);
        if ($format === 'csv') {
            $output->line(rtrim($record->csv(self::LOCALE)));

            return self::SUCCESS;
        }
        $controller = array_column($record->controller(self::LOCALE), 1, 0);
        $sets = array_map(static fn (array $row): array => array_combine($record->dataSetHeadings(self::LOCALE), $row), $record->dataSets(self::LOCALE));
        $processors = array_map(static fn (array $row): array => array_combine($record->processorHeadings(self::LOCALE), $row), $record->processors(self::LOCALE));
        if ($format === 'json') {
            $output->line((string) json_encode(['controller' => $controller, 'data_sets' => $sets, 'processors' => $processors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        foreach (['Who is responsible' => ['' => $controller], 'What is kept' => $sets, 'Who else gets it' => $processors] as $title => $rows) {
            $output->line($title);
            foreach ($rows as $row) {
                foreach ($row as $heading => $cell) {
                    $output->line(sprintf('  %s: %s', $heading, $cell));
                }
                $output->line('');
            }
        }
        $changes = Services::get($services, PolicyReview::class)->changes();
        $output->line($changes === [] ? 'The Privacy Policy was checked since the last change.' : 'The Privacy Policy needs a review:');
        $translations = Services::get($services, Translations::class);
        foreach ($changes as $change) {
            $output->line('  ' . $translations->translate($change, [], self::LOCALE));
        }

        return self::SUCCESS;
    }
}
