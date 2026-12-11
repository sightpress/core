<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Http\SystemHostResolver;

#[CoversClass(SystemHostResolver::class)]
final class SystemHostResolverTest extends TestCase
{
    public function testResolvesNamesAndKeepsAddresses(): void
    {
        $resolver = new SystemHostResolver();

        self::assertSame(['93.184.215.14'], $resolver->addresses('93.184.215.14'));
        self::assertSame(['::1'], $resolver->addresses('[::1]'));
        self::assertContains('127.0.0.1', $resolver->addresses('localhost'));
        self::assertSame([], $resolver->addresses('no-such-host.invalid'));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function numericHosts(): iterable
    {
        yield 'one decimal number' => ['2130706433', '127.0.0.1'];
        yield 'one hexadecimal number' => ['0x7f000001', '127.0.0.1'];
        yield 'two parts, hexadecimal' => ['0x7f.1', '127.0.0.1'];
        yield 'octal' => ['0177.0.0.1', '127.0.0.1'];
        yield 'three parts' => ['127.0.1', '127.0.0.1'];
        yield 'short form' => ['127.1', '127.0.0.1'];
        yield 'a trailing dot' => ['127.0.0.1.', '127.0.0.1'];
        yield 'metadata in decimal' => ['2852039166', '169.254.169.254'];
        yield 'an empty hexadecimal part is zero' => ['0x.0x.0x.0x', '0.0.0.0'];
        yield 'a lone zero' => ['0', '0.0.0.0'];
        yield 'five parts' => ['1.2.3.4.5', null];
        yield 'a part over 255' => ['256.0.0.1', null];
        yield 'a last part too big for what is left' => ['1.2.65536', null];
        yield 'one number too big' => ['4294967296', null];
        yield 'an empty part' => ['1..1', null];
        yield 'not octal' => ['08.0.0.1', null];
        yield 'not hexadecimal' => ['0xg.1', null];
        yield 'a name that ends in a number' => ['example.1', null];
        yield 'far too many digits' => ['0x0000000000000000001', '0.0.0.1'];
        yield 'over twelve digits' => ['1234567890123', null];
    }

    #[DataProvider('numericHosts')]
    public function testAHostThatEndsInANumberIsReadAsAnIpv4AddressAndNeverLookedUp(string $host, ?string $address): void
    {
        self::assertTrue(SystemHostResolver::endsInANumber($host));
        self::assertSame($address === null ? [] : [$address], new SystemHostResolver()->addresses($host));
    }

    public function testOnlyAHostWhoseLastLabelIsANumberIsNumeric(): void
    {
        self::assertFalse(SystemHostResolver::endsInANumber('example.org'));
        self::assertFalse(SystemHostResolver::endsInANumber('1.example'));
        self::assertFalse(SystemHostResolver::endsInANumber('0x7f.local.'));
        self::assertTrue(SystemHostResolver::endsInANumber('0x'));
    }
}
