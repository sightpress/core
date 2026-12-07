<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Module;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Module\Listener;
use Acme\Events\EventsModule;
use SightPress\Core\Module\LoadedModule;
use SightPress\Core\Module\ModuleAssetFolder;
use SightPress\Core\Template\ModuleAssets;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Module\ModuleCatalogue;
use SightPress\Core\Module\ModuleException;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Module\Registered;
use SightPress\Core\Module\ServiceDefinition;
use SightPress\Core\Module\UnavailableModule;
use SightPress\Core\Module\ViewPath;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Core\Tests\Support\FakeModule;
use SightPress\Core\Tests\Support\Modules\ExampleAssistantProvider;
use SightPress\Core\Tests\Support\Modules\ExampleAssistantTask;
use SightPress\Core\Tests\Support\Modules\ExampleBlockType;
use SightPress\Core\Tests\Support\Modules\ExampleCommand;
use SightPress\Core\Tests\Support\Modules\ExampleDashboardWidget;
use SightPress\Core\Tests\Support\Modules\ExampleEvent;
use SightPress\Core\Tests\Support\Modules\ExampleMigrations;
use SightPress\Core\Tests\Support\Modules\ExampleSearchBackend;
use SightPress\Core\Tests\Support\Modules\ExampleSearchProvider;
use SightPress\Core\Tests\Support\Modules\ExampleScheduledJob;
use SightPress\Core\Tests\Support\Modules\ExampleSeoProvider;
use SightPress\Core\Tests\Support\Modules\ExampleSmsProvider;
use SightPress\Core\Tests\Support\Modules\RecordingListener;
use SightPress\Module\Access\Permission;
use SightPress\Module\Admin\AdminMenuItem;
use SightPress\Module\Block\BlockIcon;
use SightPress\Module\Block\CodeLanguage;
use SightPress\Module\Placeholder\Placeholder;
use SightPress\Module\Placeholder\PlaceholderType;
use SightPress\Module\Privacy\ConsentPurpose;
use SightPress\Module\Privacy\CookieDeclaration;
use SightPress\Module\Text\Message;
use SightPress\Core\Tests\Support\Modules\ExampleCodeHighlighter;
use SightPress\Core\Tests\Support\Modules\ExamplePersonalDataProvider;
use SightPress\Core\Tests\Support\Modules\ExamplePlaceholderResolver;
use SightPress\Core\Tests\Support\Modules\ExampleProcessorSource;
use SightPress\Module\Block\BlockVariant;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\Routing\Route;
use SightPress\Module\Setting\Setting;
use SightPress\Module\Setting\SettingType;
use stdClass;

#[CoversClass(ModuleRegistry::class)]
#[CoversClass(Registered::class)]
#[CoversClass(ServiceDefinition::class)]
#[CoversClass(Listener::class)]
#[CoversClass(ViewPath::class)]
#[CoversNamespace('SightPress\Core\Module\Registrar')]
#[UsesClass(ModuleLoader::class)]
#[UsesClass(ModuleCatalogue::class)]
#[UsesClass(ModuleCandidate::class)]
#[UsesClass(UnavailableModule::class)]
#[UsesClass(ModuleSelection::class)]
#[UsesClass(LoadedModule::class)]
#[UsesClass(ModuleAssetFolder::class)]
#[UsesClass(ModuleAssets::class)]
final class ModuleRegistryTest extends TestCase
{
    private const string TRANSLATIONS = __DIR__ . '/../../Fixtures/modules/acme-events/translations';

    public function testRecordsEverythingAModuleRegistersAndWhoRegisteredIt(): void
    {
        $factory = static fn (): stdClass => new stdClass();
        $registry = $this->registry(
            new FakeModule('user'),
            new FakeModule('acme.events', ['user' => '*'], register: static function (ModuleRegistrar $r) use ($factory): void {
                $r->services()->factory('acme.events.clock', $factory, public: true);
                $r->services()->autowire(stdClass::class);
                $r->routes()->add(new Route('events.list', '/events', CallbackHandler::class));
                $r->routes()->add(new Route('events.create', '/events', CallbackHandler::class, ['POST']));
                $r->blockTypes()->add(ExampleBlockType::class);
                $r->permissions()->add(new Permission('events.manage', 'Manage events'));
                $r->migrations()->add(new ExampleMigrations('Acme\Events\Migrations', __DIR__));
                $r->adminMenu()->add(new AdminMenuItem('events', 'Events', 'events.list'));
                $r->views()->add('acme_events', __DIR__);
                $r->subscribers()->listen(ExampleEvent::class, RecordingListener::class, 10);
                $r->commands()->add(ExampleCommand::class);
                $r->settings()->add(new Setting('events.per_page', 'Events per page', SettingType::Integer, 10));
                $r->search()->addProvider(ExampleSearchProvider::class);
                $r->search()->useBackend(ExampleSearchBackend::class);
                $r->dashboard()->add(ExampleDashboardWidget::class);
                $r->assistant()->addProvider(ExampleAssistantProvider::class);
                $r->assistant()->addTask(ExampleAssistantTask::class);
                $r->seo()->addProvider(ExampleSeoProvider::class);
                $r->sms()->addProvider(ExampleSmsProvider::class);
                $r->schedule()->add(ExampleScheduledJob::class);
                $r->translations()->add(self::TRANSLATIONS . '/');
                $r->blockTypes()->addVariant('quote', new BlockVariant('ticket', 'Ticket'));
                $r->blockTypes()->addIcon(new BlockIcon('eventbrite', 'Eventbrite', '/icons/eventbrite.svg'));
                $r->blockTypes()->addCodeLanguage(new CodeLanguage('icalendar', 'iCalendar', ['ics'], ExampleCodeHighlighter::class));
                $r->blockTypes()->addCodeLanguage(new CodeLanguage('twig', 'Twig'));
                $r->privacy()->addProvider(ExamplePersonalDataProvider::class);
                $r->privacy()->addCookie(new CookieDeclaration('acme_view', new Message('Remembers the view.'), null, true));
                $r->privacy()->addProcessors(ExampleProcessorSource::class);
                $r->privacy()->addConsentPurpose(new ConsentPurpose('acme_events.map', new Message('Maps'), new Message('Shows maps.')));
                $r->placeholders()->add(new Placeholder('acme_events.venue', new Message('Venue'), new Message('Where it is.'), PlaceholderType::Text, false, ExamplePlaceholderResolver::class));
            }),
        );

        self::assertSame(['user', 'acme.events'], $registry->modules());

        $services = $registry->services();
        self::assertSame(['acme.events.clock', stdClass::class], array_keys($services));
        self::assertSame('acme.events', $services['acme.events.clock']->module);
        self::assertSame($factory, $services['acme.events.clock']->item->factory);
        self::assertTrue($services['acme.events.clock']->item->public);
        self::assertSame(stdClass::class, $services[stdClass::class]->item->class);
        self::assertNull($services[stdClass::class]->item->factory);
        self::assertFalse($services[stdClass::class]->item->public);

        self::assertSame(['events.list', 'events.create'], array_map(static fn (Registered $r) => $r->item->name, $registry->routes()));
        self::assertSame(ExampleBlockType::class, $registry->blockTypes()[0]->item);
        self::assertSame('events.manage', $registry->permissions()[0]->item->name);
        self::assertSame('Acme\Events\Migrations', $registry->migrations()[0]->item->namespace());
        self::assertSame('events', $registry->adminMenu()[0]->item->id);
        self::assertSame(['acme_events', __DIR__], [$registry->views()[0]->item->namespace, $registry->views()[0]->item->directory]);
        $listener = $registry->listeners()[0]->item;
        self::assertSame([ExampleEvent::class, RecordingListener::class, 10], [$listener->event, $listener->listener, $listener->priority]);
        self::assertSame(ExampleCommand::class, $registry->commands()[0]->item);
        self::assertSame('events.per_page', $registry->settings()[0]->item->key);
        self::assertSame('acme.events', $registry->settings()[0]->module);
        self::assertSame(ExampleSearchProvider::class, $registry->searchProviders()[0]->item);
        self::assertSame(ExampleSearchBackend::class, $registry->searchBackend()?->item);
        self::assertSame('acme.events', $registry->searchBackend()->module);
        self::assertSame(ExampleDashboardWidget::class, $registry->dashboardWidgets()[0]->item);
        self::assertSame(ExampleAssistantProvider::class, $registry->assistantProviders()[0]->item);
        self::assertSame([ExampleAssistantTask::class], array_map(static fn (Registered $r) => $r->item, $registry->assistantTasks()));

        self::assertSame(ExampleSeoProvider::class, $registry->seoProviders()[0]->item);
        self::assertSame(ExampleSmsProvider::class, $registry->smsProviders()[0]->item);
        self::assertSame(ExampleScheduledJob::class, $registry->scheduledJobs()[0]->item);
        self::assertSame([self::TRANSLATIONS], $registry->translations());
        self::assertSame(['quote', 'ticket'], [$registry->blockVariants()[0]->item['blockType'], $registry->blockVariants()[0]->item['variant']->name]);
        self::assertSame('eventbrite', $registry->blockIcons()[0]->item->name);
        self::assertSame(['icalendar', 'twig'], array_map(static fn (Registered $r) => $r->item->id, $registry->codeLanguages()), 'each language once, not once per alias');
        self::assertSame(ExamplePersonalDataProvider::class, $registry->personalDataProviders()[0]->item);
        self::assertSame('acme_view', $registry->cookies()[0]->item->name);
        self::assertSame(ExampleProcessorSource::class, $registry->processorSources()[0]->item);
        self::assertSame('acme_events.map', $registry->consentPurposes()[0]->item->key);
        self::assertSame(['acme_events.venue', 'acme.events'], [$registry->placeholders()[0]->item->name, $registry->placeholders()[0]->module]);

        self::assertTrue($registry->has('acme.events'));
        self::assertFalse($registry->has('acme.other'));
        $without = $registry->only(['user']);
        self::assertSame(['user'], $without->modules());
        self::assertFalse($without->has('acme.events'));
        self::assertSame([[], [], [], [], [], []], [
            $without->personalDataProviders(), $without->cookies(), $without->processorSources(),
            $without->consentPurposes(), $without->placeholders(), $without->codeLanguages(),
        ]);
        self::assertSame([[], [], [], [], [], [], [], [], [], [], [], [], [], [], [], [], [], [], [], []], [
            $without->services(), $without->routes(), $without->blockTypes(), $without->permissions(), $without->migrations(),
            $without->adminMenu(), $without->views(), $without->listeners(), $without->commands(), $without->settings(),
            $without->searchProviders(), $without->dashboardWidgets(), $without->assistantProviders(), $without->assistantTasks(),
            $without->seoProviders(), $without->smsProviders(), $without->scheduledJobs(), $without->translations(),
            $without->blockVariants(), $without->blockIcons(),
        ]);
        self::assertNull($without->searchBackend());
        $without->addRoute('user', new Route('events.again', '/events', CallbackHandler::class));
        self::assertSame(['events.again'], array_map(static fn (Registered $r) => $r->item->name, $without->routes()), 'the paths of left-out routes are free');
        $with = $registry->only(['user', 'acme.events']);
        self::assertSame([2, ExampleSearchBackend::class], [count($with->routes()), $with->searchBackend()?->item]);
        self::assertCount(2, $registry->routes(), 'the registry itself is unchanged');
    }

    public function testCoreKeepsItsSearchBackEndUnlessAModuleReplacesIt(): void
    {
        self::assertNull($this->registry(new FakeModule('user'))->searchBackend());
    }

    /**
     * @return iterable<string, array{Closure(ModuleRegistrar): void, string}>
     */
    public static function clashes(): iterable
    {
        yield 'service' => [
            static fn (ModuleRegistrar $r) => $r->services()->autowire(stdClass::class),
            'Service "stdClass" is registered twice: by module "first" and by module "second".',
        ];
        yield 'route name' => [
            static fn (ModuleRegistrar $r) => $r->routes()->add(new Route('x.show', '/x/' . bin2hex(random_bytes(4)), CallbackHandler::class)),
            'Route "x.show" is registered twice: by module "first" and by module "second".',
        ];
        yield 'block type' => [
            static fn (ModuleRegistrar $r) => $r->blockTypes()->add(ExampleBlockType::class),
            'Block type "' . ExampleBlockType::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'permission' => [
            static fn (ModuleRegistrar $r) => $r->permissions()->add(new Permission('x.manage', 'Manage')),
            'Permission "x.manage" is registered twice: by module "first" and by module "second".',
        ];
        yield 'migration namespace' => [
            static fn (ModuleRegistrar $r) => $r->migrations()->add(new ExampleMigrations('X\Migrations', __DIR__)),
            'Migration namespace "X\Migrations" is registered twice: by module "first" and by module "second".',
        ];
        yield 'admin menu entry' => [
            static fn (ModuleRegistrar $r) => $r->adminMenu()->add(new AdminMenuItem('x', 'X', 'x.show')),
            'Admin menu entry "x" is registered twice: by module "first" and by module "second".',
        ];
        yield 'view namespace' => [
            static fn (ModuleRegistrar $r) => $r->views()->add('x', __DIR__),
            'View namespace "x" is registered twice: by module "first" and by module "second".',
        ];
        yield 'command' => [
            static fn (ModuleRegistrar $r) => $r->commands()->add(ExampleCommand::class),
            'Command "' . ExampleCommand::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'setting' => [
            static fn (ModuleRegistrar $r) => $r->settings()->add(new Setting('x.size', 'Size', SettingType::Integer, 1)),
            'Setting "x.size" is registered twice: by module "first" and by module "second".',
        ];
        yield 'search provider' => [
            static fn (ModuleRegistrar $r) => $r->search()->addProvider(ExampleSearchProvider::class),
            'Search document provider "' . ExampleSearchProvider::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'search back-end' => [
            static fn (ModuleRegistrar $r) => $r->search()->useBackend(ExampleSearchBackend::class),
            'Module "second" replaces the search back-end with ' . ExampleSearchBackend::class . ', but module "first" already replaced it with '
            . ExampleSearchBackend::class . '. Turn one of them off.',
        ];
        yield 'dashboard widget' => [
            static fn (ModuleRegistrar $r) => $r->dashboard()->add(ExampleDashboardWidget::class),
            'Dashboard widget "' . ExampleDashboardWidget::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'assistant provider' => [
            static fn (ModuleRegistrar $r) => $r->assistant()->addProvider(ExampleAssistantProvider::class),
            'Assistant provider "' . ExampleAssistantProvider::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'assistant task' => [
            static fn (ModuleRegistrar $r) => $r->assistant()->addTask(ExampleAssistantTask::class),
            'Assistant task "' . ExampleAssistantTask::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'SEO provider' => [
            static fn (ModuleRegistrar $r) => $r->seo()->addProvider(ExampleSeoProvider::class),
            'SEO provider "' . ExampleSeoProvider::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'text message provider' => [
            static fn (ModuleRegistrar $r) => $r->sms()->addProvider(ExampleSmsProvider::class),
            'Text message provider "' . ExampleSmsProvider::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'scheduled job' => [
            static fn (ModuleRegistrar $r) => $r->schedule()->add(ExampleScheduledJob::class),
            'Scheduled job "' . ExampleScheduledJob::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'translation folder' => [
            static fn (ModuleRegistrar $r) => $r->translations()->add(self::TRANSLATIONS),
            'Translation folder "' . self::TRANSLATIONS . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'block variant' => [
            static fn (ModuleRegistrar $r) => $r->blockTypes()->addVariant('quote', new BlockVariant('card', 'Card')),
            'Block variant "quote:card" is registered twice: by module "first" and by module "second".',
        ];
        yield 'icon' => [
            static fn (ModuleRegistrar $r) => $r->blockTypes()->addIcon(new BlockIcon('rss', 'RSS', '/rss.svg')),
            'Icon "rss" is registered twice: by module "first" and by module "second".',
        ];
        yield 'code language' => [
            static fn (ModuleRegistrar $r) => $r->blockTypes()->addCodeLanguage(new CodeLanguage('yaml', 'YAML', ['yml'])),
            'Code language "yaml" is registered twice: by module "first" and by module "second".',
        ];
        yield 'personal data provider' => [
            static fn (ModuleRegistrar $r) => $r->privacy()->addProvider(ExamplePersonalDataProvider::class),
            'Personal data provider "' . ExamplePersonalDataProvider::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'cookie' => [
            static fn (ModuleRegistrar $r) => $r->privacy()->addCookie(new CookieDeclaration('acme_view', new Message('View.'), null, true)),
            'Cookie "acme_view" is registered twice: by module "first" and by module "second".',
        ];
        yield 'processor source' => [
            static fn (ModuleRegistrar $r) => $r->privacy()->addProcessors(ExampleProcessorSource::class),
            'Processor source "' . ExampleProcessorSource::class . '" is registered twice: by module "first" and by module "second".',
        ];
        yield 'consent purpose' => [
            static fn (ModuleRegistrar $r) => $r->privacy()->addConsentPurpose(new ConsentPurpose('acme.maps', new Message('Maps'), new Message('Maps.'))),
            'Consent purpose "acme.maps" is registered twice: by module "first" and by module "second".',
        ];
        yield 'placeholder' => [
            static fn (ModuleRegistrar $r) => $r->placeholders()->add(new Placeholder('acme.venue', new Message('Venue'), new Message('Venue.'), PlaceholderType::Text, false, ExamplePlaceholderResolver::class)),
            'Placeholder "acme.venue" is registered twice: by module "first" and by module "second".',
        ];
    }

    public function testACodeLanguageAliasCantTakeAnotherLanguagesId(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('Code language "yml" is registered twice: by module "first" and by module "second".');

        $this->registry(
            new FakeModule('first', register: static fn (ModuleRegistrar $r) => $r->blockTypes()->addCodeLanguage(new CodeLanguage('yml', 'YML'))),
            new FakeModule('second', register: static fn (ModuleRegistrar $r) => $r->blockTypes()->addCodeLanguage(new CodeLanguage('yaml', 'YAML', ['yml']))),
        );
    }

    /**
     * @param Closure(ModuleRegistrar): void $register
     */
    #[DataProvider('clashes')]
    public function testTwoModulesCantRegisterTheSameThing(Closure $register, string $message): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage($message);

        $this->registry(new FakeModule('first', register: $register), new FakeModule('second', register: $register));
    }

    public function testTwoRoutesCantAnswerTheSameMethodAndPath(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage(
            'Route "b.list" of module "second" answers GET /list, like route "a.list" of module "first".',
        );

        $this->registry(
            new FakeModule('first', register: static fn (ModuleRegistrar $r) => $r->routes()->add(
                new Route('a.list', '/list', CallbackHandler::class, ['GET', 'HEAD']),
            )),
            new FakeModule('second', register: static fn (ModuleRegistrar $r) => $r->routes()->add(
                new Route('b.list', '/list', CallbackHandler::class, ['POST', 'GET']),
            )),
        );
    }

    public function testListenersMayBeRegisteredByManyModules(): void
    {
        $listen = static fn (ModuleRegistrar $r) => $r->subscribers()->listen(ExampleEvent::class, RecordingListener::class);

        $registry = $this->registry(new FakeModule('first', register: $listen), new FakeModule('second', register: $listen));

        self::assertSame(['first', 'second'], array_map(static fn (Registered $r) => $r->module, $registry->listeners()));
    }

    public function testInvalidValuesFromAModuleNameTheModule(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessageMatches('/^Module "acme.events" could not register: Permission name /');

        $this->registry(new FakeModule('acme.events', register: static fn (ModuleRegistrar $r) => $r->permissions()->add(
            new Permission('Not Valid', 'Label'),
        )));
    }

    /**
     * @return iterable<string, array{Closure(ModuleRegistrar): void, string}>
     */
    public static function invalidRegistrations(): iterable
    {
        yield 'service class does not exist' => [
            static fn (ModuleRegistrar $r) => $r->services()->autowire('Acme\Missing'), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers service class Acme\Missing, which does not exist.',
        ];
        yield 'service without id' => [
            static fn (ModuleRegistrar $r) => $r->services()->factory(' ', static fn (): stdClass => new stdClass()),
            'Module "acme" registers a service without an id.',
        ];
        yield 'block type is not a block type' => [
            static fn (ModuleRegistrar $r) => $r->blockTypes()->add(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers block type stdClass, which is not a class that implements SightPress\Module\Block\BlockType.',
        ];
        yield 'migration namespace is invalid' => [
            static fn (ModuleRegistrar $r) => $r->migrations()->add(new ExampleMigrations('Acme\\\\Bad-Name', __DIR__)),
            'Module "acme" registers migrations in "Acme\\\\Bad-Name", which is not a valid PHP namespace.',
        ];
        yield 'migration folder is missing' => [
            static fn (ModuleRegistrar $r) => $r->migrations()->add(new ExampleMigrations('Acme\Migrations', '/nowhere')),
            'Module "acme" registers migrations in /nowhere, which is not a folder.',
        ];
        yield 'view namespace is invalid' => [
            static fn (ModuleRegistrar $r) => $r->views()->add('Acme', __DIR__),
            'Module "acme" registers views under "Acme": use lower-case letters, digits and "_".',
        ];
        yield 'view folder is relative' => [
            static fn (ModuleRegistrar $r) => $r->views()->add('acme', 'templates'),
            'Module "acme" registers views in templates, which is not an absolute path to a folder.',
        ];
        yield 'view folder is missing' => [
            static fn (ModuleRegistrar $r) => $r->views()->add('acme', '/nowhere'),
            'Module "acme" registers views in /nowhere, which is not an absolute path to a folder.',
        ];
        yield 'event does not exist' => [
            static fn (ModuleRegistrar $r) => $r->subscribers()->listen('Acme\Missing', RecordingListener::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" listens to event Acme\Missing, which is not a class or interface.',
        ];
        yield 'listener is not invokable' => [
            static fn (ModuleRegistrar $r) => $r->subscribers()->listen(\Stringable::class, stdClass::class),
            'Module "acme" registers listener stdClass, which is not an invokable class.',
        ];
        yield 'command is not a command' => [
            static fn (ModuleRegistrar $r) => $r->commands()->add(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers command stdClass, which is not a class that implements SightPress\Module\Console\Command.',
        ];
        yield 'search provider is not a provider' => [
            static fn (ModuleRegistrar $r) => $r->search()->addProvider(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers search document provider stdClass, which is not a class that implements SightPress\Module\Search\SearchDocumentProvider.',
        ];
        yield 'search back-end is not a back-end' => [
            static fn (ModuleRegistrar $r) => $r->search()->useBackend(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers search back-end stdClass, which is not a class that implements SightPress\Module\Search\SearchBackend.',
        ];
        yield 'dashboard widget is not a widget' => [
            static fn (ModuleRegistrar $r) => $r->dashboard()->add(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers dashboard widget stdClass, which is not a class that implements SightPress\Module\Dashboard\DashboardWidget.',
        ];
        yield 'assistant provider is not a provider' => [
            static fn (ModuleRegistrar $r) => $r->assistant()->addProvider(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers assistant provider stdClass, which is not a class that implements SightPress\Module\Assistant\AssistantProvider.',
        ];
        yield 'SEO provider is not a provider' => [
            static fn (ModuleRegistrar $r) => $r->seo()->addProvider(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers SEO provider stdClass, which is not a class that implements SightPress\Module\Seo\SeoProvider.',
        ];
        yield 'text message provider is not a provider' => [
            static fn (ModuleRegistrar $r) => $r->sms()->addProvider(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers text message provider stdClass, which is not a class that implements SightPress\Module\Sms\SmsProvider.',
        ];
        yield 'scheduled job is not a job' => [
            static fn (ModuleRegistrar $r) => $r->schedule()->add(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers scheduled job stdClass, which is not a class that implements SightPress\Module\Schedule\ScheduledJob.',
        ];
        yield 'translations folder is missing' => [
            static fn (ModuleRegistrar $r) => $r->translations()->add('/nowhere'),
            'Module "acme" registers translations in /nowhere, which is not a folder.',
        ];
        yield 'translations in core\'s domain' => [
            static fn (ModuleRegistrar $r) => $r->translations()->add(dirname(__DIR__, 2) . '/Fixtures/translations/messages-domain'),
            'Module "acme" registers translations in the "messages" domain, which is core\'s. Name its files after its own domain, for example "acme.en.xlf".',
        ];
        yield 'translations without the source' => [
            static fn (ModuleRegistrar $r) => $r->translations()->add(dirname(__DIR__, 2) . '/Fixtures/translations/no-source'),
            'without an English file ("<domain>.en.xlf"), the source language.',
        ];
        yield 'personal data provider is not a provider' => [
            static fn (ModuleRegistrar $r) => $r->privacy()->addProvider(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers personal data provider stdClass, which is not a class that implements SightPress\Module\Privacy\PersonalDataProvider.',
        ];
        yield 'processor source is not a source' => [
            static fn (ModuleRegistrar $r) => $r->privacy()->addProcessors(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers processor source stdClass, which is not a class that implements SightPress\Module\Privacy\ProcessorSource.',
        ];
        yield 'placeholder resolver is not a resolver' => [
            static fn (ModuleRegistrar $r) => $r->placeholders()->add(new Placeholder('acme.venue', new Message('Venue'), new Message('Venue.'), PlaceholderType::Text, false, stdClass::class)), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers placeholder "acme.venue" with resolver stdClass, which is not a class that implements SightPress\Module\Placeholder\PlaceholderResolver.',
        ];
        yield 'placeholder with one of core\'s names' => [
            static fn (ModuleRegistrar $r) => $r->placeholders()->add(new Placeholder('site.venue', new Message('Venue'), new Message('Venue.'), PlaceholderType::Text, false, ExamplePlaceholderResolver::class)),
            'Module "acme" registers placeholder "site.venue", but names that start with "site.", "page." and "user." are core\'s.',
        ];
        yield 'code highlighter is not a highlighter' => [
            static fn (ModuleRegistrar $r) => $r->blockTypes()->addCodeLanguage(new CodeLanguage('yaml', 'YAML', [], stdClass::class)), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers code language "yaml" with highlighter stdClass, which is not a class that implements SightPress\Module\Block\CodeHighlighter.',
        ];
        yield 'assistant task is not a task' => [
            static fn (ModuleRegistrar $r) => $r->assistant()->addTask(stdClass::class), // @phpstan-ignore argument.type (deliberately invalid)
            'Module "acme" registers assistant task stdClass, which is not a class that implements SightPress\Module\Assistant\AssistantTask.',
        ];
    }

    /**
     * @param Closure(ModuleRegistrar): void $register
     */
    #[DataProvider('invalidRegistrations')]
    public function testInvalidRegistrationsSayWhatIsWrong(Closure $register, string $message): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage($message);

        $this->registry(new FakeModule('acme', register: $register));
    }

    public function testAModuleMayOnlyUsePublicServicesOfModulesItRequires(): void
    {
        $registry = $this->registry(
            new FakeModule('media', register: static function (ModuleRegistrar $r): void {
                $r->services()->factory('media.public', static fn (): stdClass => new stdClass(), public: true);
                $r->services()->factory('media.private', static fn (): stdClass => new stdClass());
            }),
            new FakeModule('gallery', ['media' => '*']),
            new FakeModule('blog'),
        );

        self::assertTrue($registry->canUse('media', 'media.private'), 'own service');
        self::assertTrue($registry->canUse('blog', 'core.service'), 'core service');
        self::assertTrue($registry->canUse('gallery', 'media.public'), 'public service of a required module');
        self::assertFalse($registry->canUse('gallery', 'media.private'), 'private service');
        self::assertFalse($registry->canUse('blog', 'media.public'), 'module not required');
        self::assertFalse($registry->canUse('unknown', 'media.public'), 'unknown module');
        $registry->assertCanUse('gallery', 'media.public');

        try {
            $registry->assertCanUse('gallery', 'media.private');
            self::fail('A private service was handed out.');
        } catch (ModuleException $exception) {
            self::assertSame('Module "gallery" uses service "media.private", which is private to module "media".', $exception->getMessage());
        }

        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage(
            'Module "blog" uses service "media.public" of module "media" but does not require that module. '
            . 'Add "media" to the requirements in its manifest.',
        );

        $registry->assertCanUse('blog', 'media.public');
    }

    public function testAnExternalModuleThatFailsToRegisterIsLeftOutWithTheModulesThatNeedIt(): void
    {
        $route = static fn (string $name, string $path): Closure => static fn (ModuleRegistrar $r) => $r->routes()->add(new Route($name, $path, CallbackHandler::class));
        $catalogue = new ModuleLoader('0.2.0')->catalogue([
            new ModuleCandidate(new FakeModule('site', required: true, register: $route('home', '/')), 'sightpress/core'),
            new ModuleCandidate(new FakeModule('acme.broken', register: static function (ModuleRegistrar $r): void {
                $r->routes()->add(new Route('acme.broken', '/broken', CallbackHandler::class));
                throw new \RuntimeException('Settings file missing.');
            }), 'acme/broken', '*'),
            new ModuleCandidate(new FakeModule('acme.invalid', register: static fn (ModuleRegistrar $r) => $r->permissions()->add(new Permission('Not Valid', 'Label'))), 'acme/invalid', '*'),
            new ModuleCandidate(new FakeModule('acme.addon', ['acme.broken' => '*']), 'acme/addon', '*'),
            new ModuleCandidate(new FakeModule('acme.events', register: $route('acme.events', '/events')), 'acme/events', '*'),
        ]);

        $registry = ModuleRegistry::register($catalogue->resolve(new ModuleSelection()));

        self::assertSame(['site', 'acme.events'], $registry->modules());
        self::assertSame(['home', 'acme.events'], array_map(static fn (Registered $route): string => $route->item->name, $registry->routes()));
        self::assertSame([
            'acme.broken (acme/broken): It could not register: Settings file missing.',
            'acme.invalid (acme/invalid): It could not register: Permission name is not valid ("Not Valid"): use at least two lower-case words joined by dots, for example "events.manage".',
            'acme.addon (acme/addon): It needs module "acme.broken", which could not start.',
        ], array_map(static fn (UnavailableModule $module): string => $module->identity() . ': ' . $module->reason, $registry->failures()));

        $without = $catalogue->without($registry->failures());
        self::assertSame(['site', 'acme.events'], $without->ids());
        self::assertSame($registry->failures(), $without->unavailable());
    }

    public function testACoreModuleThatFailsToRegisterStopsTheTenant(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Settings file missing.');

        $this->registry(new FakeModule('site', register: static fn (ModuleRegistrar $r) => throw new \RuntimeException('Settings file missing.')));
    }

    public function testTheStaticFilesOfExternalModulesThatAreOn(): void
    {
        $registry = ModuleRegistry::register(new ModuleLoader('0.7.0')->catalogue([
            new ModuleCandidate(new FakeModule('user'), 'sightpress/core'),
            new ModuleCandidate(new EventsModule(), 'acme/events', '*'),
        ])->resolve(new ModuleSelection()));

        self::assertSame(realpath(__DIR__ . '/../../Fixtures/modules/acme-events/assets'), $registry->assets()->folder(EventsModule::ID));
        self::assertNull($registry->assets()->folder('user'), 'core\'s own modules keep their files in core');
        self::assertNull($registry->only(['user'])->assets()->folder(EventsModule::ID), 'off for the site');
    }

    private function registry(FakeModule ...$modules): ModuleRegistry
    {
        $candidates = array_map(
            static fn (FakeModule $module): ModuleCandidate => new ModuleCandidate($module, 'sightpress/core'),
            array_values($modules),
        );

        return ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue($candidates)->resolve(new ModuleSelection()));
    }
}
