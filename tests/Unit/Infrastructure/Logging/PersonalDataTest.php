<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Logging;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SightPress\Core\Infrastructure\Logging\PersonalData;
use SightPress\Core\Template\Message;

#[CoversClass(PersonalData::class)]
#[UsesClass(Message::class)]
final class PersonalDataTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'email' => ['Sent to Canary.H18+x@example.org.', 'Sent to [email].'];
        yield 'email in an address' => ['GET https://api.example/x?email=canary%40example.org', 'GET https://api.example/x?email=[email]'];
        yield 'international phone' => ['Text +44 7700 900123 now', 'Text [phone] now'];
        yield 'E.164 phone' => ['to=+447700900123&x', 'to=[phone]&x'];
        yield 'phone in an address' => ['?To=%2B447700900123', '?To=[phone]'];
        yield 'national phone' => ['call 07700 900123 or 0612345678.', 'call [phone] or [phone].'];
        yield 'IPv4' => ['from 203.0.113.77.', 'from [ip].'];
        yield 'IPv6' => ['from 2001:db8::7 and ::1', 'from [ip] and [ip]'];
        yield 'MySQL duplicate' => ["Duplicate entry 'canary@example.org' for key 'users.email'", "Duplicate entry '[value]' for key 'users.email'"];
        yield 'MySQL duplicate name' => ["Duplicate entry 'Zebedee\\'s' for key 'x'", "Duplicate entry '[value]' for key 'x'"];
        yield 'PostgreSQL key' => ['DETAIL:  Key (lower(email))=(Zebedee) already exists.', 'DETAIL:  Key (lower(email))=([value]) already exists.'];
        yield 'PostgreSQL input' => ['invalid input syntax for type integer: "Zebedee"', 'invalid input syntax for type integer: "[value]"'];
        yield 'not personal' => [
            'UNIQUE constraint failed: users.email at 2026-12-08T10:00:00+00:00 in Foo::bar() line 123, version 0.7.0, 10:00:00, 1234567, 12:34',
            'UNIQUE constraint failed: users.email at 2026-12-08T10:00:00+00:00 in Foo::bar() line 123, version 0.7.0, 10:00:00, 1234567, 12:34',
        ];
        yield 'not an IP' => ['999.1.1.1 and 1:2:3', '999.1.1.1 and 1:2:3'];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('texts')]
    public function testItMasksPersonalDataInText(string $text, string $masked): void
    {
        self::assertSame($masked, PersonalData::scrub($text));
    }

    public function testTextThatIsNotUtf8IsMaskedToo(): void
    {
        self::assertSame('?[email]', PersonalData::scrub("\xFFcanary@example.org"));
    }

    public function testKnownFieldsHaveAMask(): void
    {
        self::assertSame('[email]', PersonalData::maskFor('Email'));
        self::assertSame('[name]', PersonalData::maskFor('first-name'));
        self::assertSame('[phone]', PersonalData::maskFor('phone'));
        self::assertSame('[ip]', PersonalData::maskFor('ip_address'));
        self::assertSame('[secret]', PersonalData::maskFor('password'));
        self::assertNull(PersonalData::maskFor('name'), 'too often a module, role or site');
        self::assertNull(PersonalData::maskFor(0));
    }

    public function testAMessageForALogMasksItsKnownFieldsAndThePatterns(): void
    {
        $message = new Message('{first_name} at {email} has {count} pages, from {other}.', ['first_name' => 'Zebedee', 'email' => 'not quite an address', 'count' => 2, 'other' => '203.0.113.77']);

        self::assertSame('[name] at [email] has 2 pages, from [ip].', PersonalData::message($message));
        self::assertSame('zebedee at not quite an address has 2 pages, from 203.0.113.77.', (string) $message->lowerFirst(), 'the message keeps the values');
        self::assertSame('x [email]', PersonalData::message(new Message('X {email}', ['email' => 'a@b.co'], true)));
    }

    public function testAnExceptionBecomesPlainValuesWithMaskedMessagesAndNoTrace(): void
    {
        $exception = new RuntimeException('Failed for canary@example.org', 7, new LogicException('From 203.0.113.77'));

        $described = PersonalData::throwable($exception);

        self::assertSame(RuntimeException::class, $described['class']);
        self::assertSame('Failed for [email]', $described['message']);
        self::assertSame(7, $described['code']);
        self::assertSame(__FILE__ . ':' . $exception->getLine(), $described['file']);
        self::assertSame(['class' => LogicException::class, 'message' => 'From [ip]', 'code' => 0, 'file' => __FILE__ . ':' . $exception->getPrevious()?->getLine()], $described['previous'] ?? null);
        self::assertSame('x', PersonalData::throwable($exception, static fn (): string => 'x')['message']);
    }

    public function testALongChainOfCausesIsCut(): void
    {
        $exception = new RuntimeException('0');
        for ($i = 1; $i <= 12; ++$i) {
            $exception = new RuntimeException((string) $i, 0, $exception);
        }

        $described = PersonalData::throwable($exception);
        $depth = 0;
        while (isset($described['previous'])) {
            /** @var array{class: class-string, message: string, code: int|string, file: string, previous?: array<string, mixed>} $described */
            $described = $described['previous'];
            ++$depth;
        }

        self::assertSame(10, $depth);
    }

    public function testAStringCodeIsKept(): void
    {
        $exception = new \PDOException('x');
        $property = new \ReflectionProperty(\Exception::class, 'code');
        $property->setValue($exception, '23000');

        self::assertSame('23000', PersonalData::throwable($exception)['code']);
    }
}
