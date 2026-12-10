<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Logging;

use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SightPress\Core\Infrastructure\Logging\PersonalData;
use SightPress\Core\Infrastructure\Logging\PersonalDataProcessor;
use SightPress\Core\Infrastructure\Logging\PersonalDataScrubber;
use SightPress\Core\Template\Message;
use SightPress\Module\Sms\SmsFailure;

#[CoversClass(PersonalDataScrubber::class)]
#[CoversClass(PersonalDataProcessor::class)]
#[UsesClass(PersonalData::class)]
#[UsesClass(Message::class)]
final class PersonalDataScrubberTest extends TestCase
{
    private const string NAME = 'Zebedee';

    public function testTheRequestsAddressAndTypedPersonalFieldsAreMaskedWordForWord(): void
    {
        $scrubber = new PersonalDataScrubber();
        $request = new ServerRequest('POST', '/register', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.77']);
        $scrubber->rememberRequest($request->withQueryParams(['display_name' => 'Querida'])->withParsedBody([
            'first_name' => self::NAME,
            'last_name' => 'Quillfeather Smith',
            'Name' => 'Nia',
            'remote_addr' => '198.51.100.1',
            'email' => 'not an address',
            'password' => 'hunter22',
            'title' => 'Not personal',
            'phone' => ['not', 'a', 'string'],
            'short' => 'Al',
            0 => 'numbered',
        ]));

        self::assertSame(
            '[name] [name] and [name] typed [email] with [secret] from [ip]; Zebedees and Not personal stay.',
            $scrubber->scrub('zebedee Quillfeather Smith and Querida typed not an address with hunter22 from 203.0.113.77; Zebedees and Not personal stay.'),
        );

        $scrubber->rememberRequest(new ServerRequest('GET', '/'));
        self::assertSame('Zebedee', $scrubber->scrub('Zebedee'), 'the next request forgets them');
    }

    public function testACommandsKnownFieldsAreRemembered(): void
    {
        $scrubber = new PersonalDataScrubber();

        $scrubber->rememberFields(['first-name' => self::NAME, 'name' => 'Site name', 'force' => true, 'email' => 'Al']);

        self::assertSame('[name] Site name Al', $scrubber->scrub('Zebedee Site name Al'));
    }

    public function testContextValuesAreMaskedByFieldAndByPattern(): void
    {
        $scrubber = new PersonalDataScrubber();
        $date = new DateTimeImmutable('2026-12-08 10:00:00');
        $object = new class () {
            public string $email = 'canary@example.org';

            public string $site = 'demo';
        };

        $scrubbed = $scrubber->scrubArray([
            'email' => 'canary@example.org',
            'first_name' => self::NAME,
            'phone' => null,
            'ip' => '',
            'reason' => 'Sent to canary@example.org',
            'count' => 3,
            'when' => $date,
            'failure' => SmsFailure::Unavailable,
            'nested' => ['to' => '+447700900123', 'deeper' => [[[[[[[['too deep']]]]]]]]],
            'exception' => new RuntimeException('From 203.0.113.77'),
            'message' => new Message('For {email}', ['email' => 'canary@example.org']),
            'json' => new class () implements \JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return ['phone' => '+447700900123'];
                }
            },
            'object' => $object,
            'resource' => fopen('php://memory', 'r'),
        ]);

        self::assertSame('[email]', $scrubbed['email']);
        self::assertSame('[name]', $scrubbed['first_name']);
        self::assertNull($scrubbed['phone']);
        self::assertSame('', $scrubbed['ip']);
        self::assertSame('Sent to [email]', $scrubbed['reason']);
        self::assertSame(3, $scrubbed['count']);
        self::assertSame($date, $scrubbed['when']);
        self::assertSame(SmsFailure::Unavailable, $scrubbed['failure']);
        self::assertSame(['to' => '[phone]', 'deeper' => [[[[[[['[…]']]]]]]]], $scrubbed['nested']);
        self::assertIsArray($scrubbed['exception']);
        self::assertSame('From [ip]', $scrubbed['exception']['message']);
        self::assertSame('For [email]', $scrubbed['message']);
        self::assertSame(['phone' => '[phone]'], $scrubbed['json']);
        self::assertSame(['class' => $object::class, 'email' => '[email]', 'site' => 'demo'], $scrubbed['object']);
        self::assertSame('[resource (stream)]', $scrubbed['resource']);
    }

    public function testTheProcessorMasksEveryPartOfARecordBeforeTheValuesAreFilledIn(): void
    {
        $scrubber = new PersonalDataScrubber();
        $scrubber->rememberFields(['last_name' => 'Quillfeather']);
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler]);
        $logger->pushProcessor(new PsrLogMessageProcessor(removeUsedContextFields: true));
        $logger->pushProcessor(new PersonalDataProcessor($scrubber));
        $logger->pushProcessor(static fn (\Monolog\LogRecord $record): \Monolog\LogRecord => $record->with(extra: ['client_ip' => '203.0.113.77']));

        $logger->debug('Quillfeather {first_name} wrote from {address} to canary@example.org', ['first_name' => self::NAME, 'address' => '203.0.113.77', 'kept' => 'Quillfeather']);

        $record = $handler->getRecords()[0];
        self::assertSame(Level::Debug, $record->level);
        self::assertSame('[name] [name] wrote from [ip] to [email]', $record->message);
        self::assertSame(['kept' => '[name]'], $record->context);
        self::assertSame(['client_ip' => '[ip]'], $record->extra);
    }
}
