<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Command;

use SightPress\Core\Template\Catalogue\CatalogueChecker;
use SightPress\Core\Template\CatalogueFolders;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\Console\CommandParameter;
use SightPress\Module\Console\CommandParameterType;

/**
 * `translations:check [<path>] [--report] [--final]`: checks the interface text catalogues ({@see CatalogueChecker}) of
 * a folder, or of a package that has them in `translations/` or `resources/translations/`. Without a path it checks the
 * ones in use: core's and every module's. `--report` also says how much of each file is reviewed (`state="final"`);
 * `--final` fails when a language or region that people are offered isn't reviewed completely (before a release).
 */
final readonly class CheckTranslationsCommand implements Command
{
    public function __construct(
        private CatalogueFolders $folders,
        private CatalogueChecker $checker = new CatalogueChecker(),
    ) {
    }

    public function name(): string
    {
        return 'translations:check';
    }

    public function description(): string
    {
        return 'Checks interface translations: language files are complete, region files hold only differences.';
    }

    public function parameters(): array
    {
        return [
            new CommandParameter('path', 'Folder of the translations, or of the package they are in; leave it out to check the ones in use.', ask: false),
            new CommandParameter('report', 'Also say how much of each file a fluent speaker has reviewed.', CommandParameterType::Flag),
            new CommandParameter('final', 'Fail when a language or region that is offered is not reviewed completely.', CommandParameterType::Flag),
        ];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        $path = rtrim(trim($input->argument('path') ?? ''), '/');
        $problems = [];
        $count = 0;
        foreach ($path === '' ? $this->folders->folders : [self::folder($path)] as $folder) {
            $check = $this->checker->check($folder);
            $problems = [...$problems, ...$check->problems];
            $count += count($check->files);
            foreach ($check->files as $file) {
                if ($input->flag('report')) {
                    $output->line(sprintf('%s: %d %s, %d%% final%s.', $file->name, $file->texts, $file->texts === 1 ? 'text' : 'texts', $file->percent(), $file->offered ? '' : ', not offered'));
                }
                if ($input->flag('final') && $file->offered && $file->final < $file->texts) {
                    $problems[] = sprintf('%s: offered, but %d of its %d texts are not reviewed.', $file->name, $file->texts - $file->final, $file->texts);
                }
            }
        }
        foreach ($problems as $problem) {
            $output->error($problem);
        }
        if ($problems !== []) {
            $output->error(sprintf('The translations have %d %s.', count($problems), count($problems) === 1 ? 'problem' : 'problems'));

            return self::FAILURE;
        }
        $output->line(sprintf('The translations pass: %d %s checked.', $count, $count === 1 ? 'file' : 'files'));

        return self::SUCCESS;
    }

    private static function folder(string $path): string
    {
        foreach (['/resources/translations', '/translations'] as $inside) {
            if (is_dir($path . $inside)) {
                return $path . $inside;
            }
        }

        return $path;
    }
}
