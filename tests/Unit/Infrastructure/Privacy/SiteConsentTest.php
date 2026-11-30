<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Privacy;

use InvalidArgumentException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SightPress\Core\Infrastructure\Privacy\ConsentChanged;
use SightPress\Core\Infrastructure\Privacy\ConsentEntry;
use SightPress\Core\Infrastructure\Privacy\ConsentRecords;
use SightPress\Core\Infrastructure\Privacy\PrivacyExtensions;
use SightPress\Core\Infrastructure\Privacy\SiteConsent;
use SightPress\Core\Module\ModuleCandidate;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Privacy\Consent\ConsentData;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\FakeModule;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\Privacy\SiteTables;
use SightPress\Core\Tests\Support\RecordingEvents;
use SightPress\Core\Tests\Support\RecordingLogger;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\Privacy\ConsentPurpose;
use SightPress\Module\Privacy\UserRef;
use SightPress\Module\Text\Message;

#[CoversClass(SiteConsent::class)]
#[CoversClass(ConsentRecords::class)]
#[CoversClass(ConsentEntry::class)]
#[CoversClass(ConsentChanged::class)]
#[CoversClass(ConsentData::class)]
#[UsesNamespace('SightPress\Core')]
final class SiteConsentTest extends TestCase
{
    private const string PURPOSE = 'acme_news.letter';

    private ConsentRecords $records;

    private RecordingEvents $events;

    private SiteConsent $consent;

    protected function setUp(): void
    {
        $connection = SiteTables::connection();
        $this->records = new ConsentRecords($connection, new FixedClock(SiteTables::now()));
        $this->events = new RecordingEvents();
        $registry = ModuleRegistry::register(new ModuleLoader('0.6.0')->catalogue([
            new ModuleCandidate(new FakeModule('acme_news', register: static function (ModuleRegistrar $registrar): void {
                $registrar->privacy()->addConsentPurpose(new ConsentPurpose(self::PURPOSE, new Message('News'), new Message('We send you news.')));
            }), 'acme/news'),
        ])->resolve(new ModuleSelection()));
        $this->consent = new SiteConsent(new PrivacyExtensions(new ArrayContainer(), $registry, new RecordingLogger()), $this->records, $connection, $this->events);
    }

    public function testKeepsWhatWasAgreedToUntilItIsWithdrawn(): void
    {
        self::assertSame([self::PURPOSE], array_map(static fn (ConsentPurpose $purpose): string => $purpose->key, $this->consent->purposes()));
        self::assertFalse($this->consent->hasConsented(1, self::PURPOSE));

        $this->consent->record(1, self::PURPOSE, '2026-11-30');
        $this->consent->record(1, self::PURPOSE, '2026-11-30');
        self::assertTrue($this->consent->hasConsented(1, self::PURPOSE));
        self::assertFalse($this->consent->hasConsented(2, self::PURPOSE));
        self::assertFalse($this->consent->hasConsented(1, 'acme_news.other'));
        self::assertEquals([new ConsentChanged(1, self::PURPOSE, true)], $this->events->events);
        self::assertEquals([new ConsentEntry(self::PURPOSE, '2026-11-30', SiteTables::now(), null)], $this->records->of(1));

        $this->consent->record(1, self::PURPOSE, '2027-01-01');
        self::assertCount(2, $this->records->of(1), 'a newer text adds a record and keeps the older one');

        $this->events->events = [];
        $this->consent->withdraw(1, self::PURPOSE);
        $this->consent->withdraw(1, self::PURPOSE);
        self::assertFalse($this->consent->hasConsented(1, self::PURPOSE));
        self::assertEquals([new ConsentChanged(1, self::PURPOSE, false)], $this->events->events, 'withdrawing twice changes nothing');
        self::assertEquals([SiteTables::now(), SiteTables::now()], array_map(static fn (ConsentEntry $entry) => $entry->withdrawnAt, $this->records->of(1)));
    }

    public function testNobodyIsAskedAboutCookies(): void
    {
        self::assertFalse($this->consent->allows(new ServerRequest('GET', '/'), self::PURPOSE));
    }

    public function testRefusesAPurposeNobodyRegisters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The consent for "acme_maps.embeds" can\'t be kept: no module that is on registers this purpose.');
        $this->consent->record(1, 'acme_maps.embeds', '2026-11-30');
    }

    public function testRefusesConsentWithoutTheVersionOfTheText(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The version of the text agreed to must have 1 to 64 characters.');
        $this->consent->record(1, self::PURPOSE, '');
    }

    public function testNothingIsKeptWhenTheFeatureCannotFollow(): void
    {
        $connection = SiteTables::connection();
        $records = new ConsentRecords($connection);
        $events = new class () implements \Psr\EventDispatcher\EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                throw new RuntimeException('The feature failed.');
            }
        };
        $records->give(1, self::PURPOSE, '2026-11-30');
        $consent = new SiteConsent(new PrivacyExtensions(new ArrayContainer(), ModuleRegistry::register([]), new RecordingLogger()), $records, $connection, $events);
        try {
            $consent->withdraw(1, self::PURPOSE);
            self::fail('The failure is hidden.');
        } catch (RuntimeException) {
            self::assertTrue($consent->hasConsented(1, self::PURPOSE));
        }
    }

    public function testExportsAndErases(): void
    {
        $this->consent->record(1, self::PURPOSE, '2026-11-30');
        $this->records->give(2, self::PURPOSE, '2026-11-30');
        $data = new ConsentData($this->records);
        $ada = new UserRef(1, 'ada@example.org');

        self::assertSame(ConsentData::KEY, $data->describe()->key);
        self::assertSame([['purpose' => self::PURPOSE, 'text_version' => '2026-11-30', 'agreed_at' => '2026-11-28T12:00:00Z', 'withdrawn_at' => null]], iterator_to_array($data->export($ada), false));
        self::assertSame(1, $data->erase($ada)->deleted);
        self::assertTrue($data->erase($ada)->isEmpty());
        self::assertCount(1, $this->records->of(2), 'nobody else is touched');
    }
}
