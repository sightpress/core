<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\CatalogueFolders;
use SightPress\Core\Template\Command\CheckTranslationsCommand;
use SightPress\Core\Tests\Support\ArrayCommandInput;
use SightPress\Core\Tests\Support\RecordingOutput;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(CheckTranslationsCommand::class)]
#[CoversClass(CatalogueFolders::class)]
#[UsesNamespace('SightPress\Core')]
final class CheckTranslationsCommandTest extends TestCase
{
    private const string FILE = '<?xml version="1.0"?><xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en-GB" trgLang="%s"><file id="f">%s</file></xliff>';

    private TemporaryDirectory $directory;

    private RecordingOutput $output;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $this->output = new RecordingOutput();
        $this->write('en', 'Save', '');
        $this->write('pt', 'Guardar', ' state="translated"');
        $this->directory->write('translations/acme.pt-PT.xlf', sprintf(self::FILE, 'pt-PT', ''));
        $this->directory->write('translations/acme.pt-BR.xlf', sprintf(self::FILE, 'pt-BR', ''));
        $this->directory->write('translations/messages.en.xlf', sprintf(self::FILE, 'en', ''));
        $this->directory->write('translations/messages.pt-PT.xlf', sprintf(self::FILE, 'pt-PT', ''));
        $this->directory->write('translations/offered.php', "<?php return ['pt-PT'];");
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testDescribesItself(): void
    {
        $command = new CheckTranslationsCommand(new CatalogueFolders([]));

        self::assertSame('translations:check', $command->name());
        self::assertStringStartsWith('Checks interface translations', $command->description());
        self::assertSame(['path', 'report', 'final'], array_map(static fn ($p): string => $p->name, $command->parameters()));
    }

    public function testChecksAPackageAndReportsHowMuchIsReviewed(): void
    {
        self::assertSame(0, $this->check(['path' => $this->directory->path . '/'], ['report']));
        self::assertContains('acme.pt.xlf: 1 text, 0% final.', $this->output->lines);
        self::assertContains('acme.pt-BR.xlf: 0 texts, 100% final, not offered.', $this->output->lines);
        self::assertContains('The translations pass: 6 files checked.', $this->output->lines);
    }

    public function testWithoutAPathItChecksTheFoldersInUse(): void
    {
        $this->directory->write('other/resources/translations/one.en.xlf', sprintf(self::FILE, 'en', ''));

        self::assertSame(0, $this->check([], [], [$this->directory->path . '/translations']));
        self::assertSame(['The translations pass: 6 files checked.'], $this->output->lines);
        self::assertSame(0, $this->check(['path' => $this->directory->path . '/other']));
        self::assertContains('The translations pass: 1 file checked.', $this->output->lines);
    }

    public function testWhatIsOfferedMustBeReviewedForARelease(): void
    {
        self::assertSame(1, $this->check(['path' => $this->directory->path . '/translations'], ['final']));
        self::assertSame(['acme.pt.xlf: offered, but 1 of its 1 texts are not reviewed.', 'The translations have 1 problem.'], $this->output->errors);
    }

    public function testSaysEverythingThatIsWrong(): void
    {
        $this->write('pt', '', '');
        $this->directory->write('translations/acme.pt-BR.xlf', sprintf(self::FILE, 'pt', ''));

        self::assertSame(1, $this->check(['path' => $this->directory->path]));
        self::assertContains('acme.pt.xlf: no translation of "Save".', $this->output->errors);
        self::assertContains('The translations have 2 problems.', $this->output->errors);
    }

    /**
     * @param array<string, string> $arguments
     * @param list<string>          $flags
     * @param list<string>          $folders
     */
    private function check(array $arguments, array $flags = [], array $folders = []): int
    {
        return new CheckTranslationsCommand(new CatalogueFolders($folders))->run(new ArrayCommandInput($arguments, flags: $flags), $this->output);
    }

    private function write(string $locale, string $target, string $state): void
    {
        $this->directory->write('translations/acme.' . $locale . '.xlf', sprintf(self::FILE, $locale, '<unit id="a"><segment' . $state . '><source>Save</source><target>' . $target . '</target></segment></unit>'));
    }
}
