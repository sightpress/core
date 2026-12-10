<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cli;

use DI\Container;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cli\ConsoleApplicationFactory;
use SightPress\Core\Cli\ConsoleCommandInput;
use SightPress\Core\Cli\ConsoleCommandOutput;
use SightPress\Core\Cli\ModuleCommand;
use SightPress\Core\Cli\ParameterValues;
use SightPress\Core\Cli\Questions;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Module\ModuleException;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Tests\Support\FakeModule;
use SightPress\Core\Tests\Support\Modules\ExampleCommand;
use SightPress\Module\Console\Command;
use SightPress\Module\Console\CommandInput;
use SightPress\Module\Console\CommandOutput;
use SightPress\Module\ModuleRegistrar;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;

#[CoversClass(ConsoleApplicationFactory::class)]
#[CoversClass(ModuleCommand::class)]
#[CoversClass(ConsoleCommandInput::class)]
#[CoversClass(ConsoleCommandOutput::class)]
#[CoversClass(\SightPress\Core\Cli\Console::class)]
#[CoversClass(\SightPress\Core\Cli\MaskedException::class)]
#[UsesNamespace('SightPress\Core\Infrastructure\Logging')]
#[UsesClass(\SightPress\Core\Template\Message::class)]
#[UsesClass(Services::class)]
#[UsesClass(ParameterValues::class)]
#[UsesClass(Questions::class)]
#[UsesNamespace('SightPress\Core\Module')]
final class ConsoleTest extends TestCase
{
    public function testRunsAModuleCommandWithItsParameters(): void
    {
        $tester = $this->tester(static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class));

        $status = $tester->run([
            'command' => 'example:echo',
            'slug' => 'demo',
            '--locale' => 'en-GB',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame("slug=demo locale=en-GB owner=- force=no extra=- missing=-\n", $tester->getDisplay());
        self::assertSame("<b>not markup</b>\n", $tester->getErrorOutput());
    }

    public function testAFlagIsOnlyOnWhenGiven(): void
    {
        $tester = $this->tester(static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class));

        $tester->run(['command' => 'example:echo', 'slug' => 'demo', '--locale' => 'cy', '--owner' => 'org', 'extra' => 'more', '--force' => true]);

        self::assertStringContainsString('owner=org force=yes extra=more', $tester->getDisplay());
    }

    public function testARequiredOptionMustBeGiven(): void
    {
        $tester = $this->tester(static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class));

        $status = $tester->run(['command' => 'example:echo', 'slug' => 'demo'], ['capture_stderr_separately' => true]);

        self::assertSame(Command::INVALID, $status);
        self::assertSame("The --locale option is required.\n", $tester->getErrorOutput());
        self::assertSame('', $tester->getDisplay());
    }

    public function testAsksForWhatIsMissingWhenSomeoneIsAtTheTerminal(): void
    {
        $tester = $this->tester(static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class));
        $tester->setInputs(['demo', ' en-GB ', 'yes']);

        $status = $tester->run(['command' => 'example:echo', '--owner' => 'org'], ['interactive' => true]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $tester->getDisplay();
        self::assertStringContainsString("The slug.\n> ", $display);
        self::assertStringContainsString("The locale.\n> ", $display);
        self::assertStringContainsString('slug=demo locale=en-GB owner=org', $display);
        self::assertStringNotContainsString("The owner.\n> ", $display, 'optional parameters are not asked for');
        self::assertStringContainsString("Here are your answers:\nThe slug: demo\nThe locale: en-GB\nThe owner: org\n", $display);
    }

    public function testAnUnansweredRequiredOptionStillStopsTheCommand(): void
    {
        $tester = $this->tester(static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class));
        $tester->setInputs(['', ' ', '']);

        $status = $tester->run(['command' => 'example:echo', 'slug' => 'demo', '--locale' => ' '], ['interactive' => true, 'capture_stderr_separately' => true]);

        self::assertSame(Command::INVALID, $status);
        self::assertSame(
            str_repeat("The locale.\n> The --locale option is required.\n", 3)
            . "That answer was not accepted 3 times, so the command stopped without changing anything. Run it again when you have the details.\n",
            $tester->getErrorOutput(),
        );
        self::assertSame('', $tester->getDisplay(), 'the command did not run');
    }

    public function testTheHelpListsTheParameters(): void
    {
        $tester = $this->tester(static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class));

        $tester->run(['command' => 'help', 'command_name' => 'example:echo']);

        $help = $tester->getDisplay();
        self::assertStringContainsString('Writes back what it was given.', $help);
        self::assertStringContainsString('The locale. (required)', $help);
        self::assertStringContainsString('Skip the question.', $help);
    }

    public function testTwoModulesCantAddCommandsWithTheSameName(): void
    {
        $container = new Container();
        $registry = $this->registry(
            static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class),
            static fn (ModuleRegistrar $r) => $r->commands()->add(SameNameCommand::class),
        );

        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('Command "example:echo" is registered twice: by module "first" and by module "second".');

        new ConsoleApplicationFactory($container, $registry)->create();
    }

    public function testErrorsGoToTheOnlyStreamWhenThereIsNoErrorStream(): void
    {
        $buffer = new BufferedOutput();
        $output = new ConsoleCommandOutput($buffer);

        $output->line('one');
        $output->error('two');
        $output->line();

        self::assertSame("one\ntwo\n\n", $buffer->fetch());
    }

    public function testAFailingCommandIsLoggedAndShownWithPersonalDataMasked(): void
    {
        [$tester, $log] = $this->failing(debug: false);

        $status = $tester->run(['command' => 'example:fail', '--email' => 'canary@example.org', '--first-name' => 'Zebedee', '-v' => true], ['capture_stderr_separately' => true]);

        self::assertSame(3, $status, 'the exception\'s code');
        $shown = $tester->getErrorOutput();
        self::assertStringContainsString('Could not reach [name] <[email]>', $shown);
        self::assertStringContainsString('Failed for [name] <[email]>', $shown);
        self::assertStringContainsString('Caused by [name] <[email]>', $shown);
        self::assertStringContainsString('Nothing personal.', $shown);
        self::assertStringContainsString('In FailingCommand.php line', $shown, 'the place the exception came from');
        self::assertStringNotContainsString('canary', $shown);
        self::assertStringNotContainsString('Zebedee', $shown);
        self::assertCount(1, $log->getRecords());
        $record = $log->getRecords()[0];
        self::assertSame('A command failed: RuntimeException: Failed for [name] <[email]>', $record->message);
        self::assertStringNotContainsString('canary', (string) json_encode($record->context));
    }

    public function testAPhpErrorInACommandIsCaughtAndMaskedToo(): void
    {
        [$tester, $log] = $this->failing(debug: false);

        $status = $tester->run(['command' => 'example:fail', '--email' => 'canary@example.org', '--error' => true], ['capture_stderr_separately' => true]);

        self::assertSame(1, $status);
        self::assertStringContainsString('Wrong type for  <[email]>', $tester->getErrorOutput());
        self::assertStringStartsWith('A command failed: TypeError', $log->getRecords()[0]->message);
    }

    public function testAnExceptionWithoutPersonalDataIsShownAsItIs(): void
    {
        [$tester] = $this->failing(debug: false);

        $tester->run(['command' => 'example:fail', '--plain' => true, '-v' => true], ['capture_stderr_separately' => true]);

        self::assertStringContainsString('[RuntimeException]', $tester->getErrorOutput());
    }

    public function testInDebugModeTheTerminalShowsEverythingButTheLogStillMasks(): void
    {
        [$tester, $log] = $this->failing(debug: true);

        $tester->run(['command' => 'example:fail', '--email' => 'canary@example.org', '--first-name' => 'Zebedee'], ['capture_stderr_separately' => true]);

        self::assertStringContainsString('Could not reach Zebedee <canary@example.org>', $tester->getErrorOutput());
        self::assertStringContainsString('Failed for Zebedee <canary@example.org>', $tester->getErrorOutput());
        self::assertSame('A command failed: RuntimeException: Failed for [name] <[email]>', $log->getRecords()[0]->message);
    }

    public function testAMistakeInHowTheCommandWasTypedIsShownNotLogged(): void
    {
        [$tester, $log] = $this->failing(debug: false);

        self::assertSame(1, $tester->run(['command' => 'example:fail', '--unknown' => 'canary@example.org'], ['capture_stderr_separately' => true]));

        self::assertStringContainsString('The "--unknown" option does not exist.', $tester->getErrorOutput());
        self::assertSame([], $log->getRecords());
    }

    public function testErrorsAreMaskedWithAScrubber(): void
    {
        $buffer = new BufferedOutput();
        $output = new ConsoleCommandOutput($buffer, new \SightPress\Core\Infrastructure\Logging\PersonalDataScrubber());

        $output->line('canary@example.org');
        $output->error('canary@example.org');

        self::assertSame("canary@example.org\n[email]\n", $buffer->fetch());
    }

    public function testUndeclaredParametersAreMissing(): void
    {
        $input = new ConsoleCommandInput(new ArrayInput([]));

        self::assertNull($input->argument('slug'));
        self::assertNull($input->option('locale'));
        self::assertFalse($input->flag('force'));
    }

    /**
     * @param \Closure(ModuleRegistrar): void $register
     */
    private function tester(\Closure $register): ApplicationTester
    {
        $application = new ConsoleApplicationFactory(new Container(), $this->registry($register))->create('1.0.0');
        $application->setAutoExit(false);

        self::assertSame('SightPress', $application->getName());
        self::assertSame('1.0.0', $application->getVersion());

        return new ApplicationTester($application);
    }

    /**
     * @return array{ApplicationTester, \Monolog\Handler\TestHandler}
     */
    private function failing(bool $debug): array
    {
        $scrubber = new \SightPress\Core\Infrastructure\Logging\PersonalDataScrubber();
        $log = new \Monolog\Handler\TestHandler();
        $logger = new \Monolog\Logger('app', [$log]);
        $logger->pushProcessor(new \Monolog\Processor\PsrLogMessageProcessor(removeUsedContextFields: true));
        $logger->pushProcessor(new \SightPress\Core\Infrastructure\Logging\PersonalDataProcessor($scrubber));
        $registry = $this->registry(static fn (ModuleRegistrar $r) => $r->commands()->add(\SightPress\Core\Tests\Support\Modules\FailingCommand::class));
        $application = new ConsoleApplicationFactory(new Container(), $registry, $logger, $debug, $scrubber)->create();
        $application->setAutoExit(false);

        return [new ApplicationTester($application), $log];
    }

    /**
     * @param \Closure(ModuleRegistrar): void ...$registers one module each
     */
    private function registry(\Closure ...$registers): ModuleRegistry
    {
        $candidates = [];
        foreach (array_values($registers) as $index => $register) {
            $candidates[] = new ModuleCandidate(
                new FakeModule(['first', 'second'][$index] ?? 'other', register: $register),
                'sightpress/core',
            );
        }

        return ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue($candidates)->resolve(new ModuleSelection()));
    }
}

final class SameNameCommand implements Command
{
    public function name(): string
    {
        return 'example:echo';
    }

    public function description(): string
    {
        return 'Clashes with the example command.';
    }

    public function parameters(): array
    {
        return [];
    }

    public function run(CommandInput $input, CommandOutput $output): int
    {
        return self::SUCCESS;
    }
}
