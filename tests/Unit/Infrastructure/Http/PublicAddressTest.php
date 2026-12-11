<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Http\PublicAddress;

#[CoversClass(PublicAddress::class)]
final class PublicAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function public(): iterable
    {
        foreach (['93.184.215.14', '8.8.8.8', '2606:2800:220:1::1', '2606:4700::1111', '::ffff:93.184.215.14', '::ffff:5db8:d70e', '::ffff:0:5db8:d70e', '64:ff9b::808:808', '::808:808', '3fff:1000::1', '2000::1', '3ffe:ffff::1', '2a00:1450:4009::1'] as $address) {
            yield $address => [$address];
        }
    }

    #[DataProvider('public')]
    public function testKnowsPublicAddresses(string $address): void
    {
        self::assertTrue(PublicAddress::is($address));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPublic(): iterable
    {
        yield 'private 10/8' => ['10.0.0.1'];
        yield 'private 172.16/12' => ['172.16.0.1'];
        yield 'private 192.168/16' => ['192.168.0.1'];
        yield 'loopback' => ['127.0.0.1'];
        yield 'another loopback' => ['127.255.0.9'];
        yield 'this network' => ['0.0.0.0'];
        yield 'link-local' => ['169.254.1.1'];
        yield 'cloud metadata' => ['169.254.169.254'];
        yield 'shared address space (Alibaba metadata)' => ['100.100.100.200'];
        yield 'benchmarking' => ['198.18.0.1'];
        yield 'IETF protocol assignments' => ['192.0.0.170'];
        yield 'documentation' => ['192.0.2.1'];
        yield 'multicast' => ['224.0.0.1'];
        yield 'reserved' => ['240.0.0.1'];
        yield 'broadcast' => ['255.255.255.255'];
        yield 'IPv6 loopback' => ['::1'];
        yield 'IPv6 unspecified' => ['::'];
        yield 'IPv6 link-local' => ['fe80::1'];
        yield 'IPv6 unique local' => ['fd00::1'];
        yield 'AWS IPv6 metadata' => ['fd00:ec2::254'];
        yield 'IPv6 multicast' => ['ff02::1'];
        yield 'IPv6 documentation' => ['2001:db8::1'];
        yield 'IPv4-mapped private' => ['::ffff:10.0.0.1'];
        yield 'IPv4-mapped loopback in hexadecimal' => ['::ffff:7f00:1'];
        yield 'IPv4-mapped metadata' => ['::ffff:169.254.169.254'];
        yield 'IPv4-translated loopback' => ['::ffff:0:7f00:1'];
        yield 'IPv4-compatible loopback' => ['::127.0.0.1'];
        yield 'NAT64 loopback' => ['64:ff9b::7f00:1'];
        yield 'NAT64 metadata' => ['64:ff9b::169.254.169.254'];
        yield 'local-use NAT64' => ['64:ff9b:1::808:808'];
        yield 'IPv4-compatible metadata' => ['::a9fe:a9fe'];
        yield 'IPv4-compatible private' => ['::10.0.0.1'];
        yield 'IPv4-compatible metadata, written out' => ['0000:0000:0000:0000:0000:0000:a9fe:a9fe'];
        yield 'IPv4-translated metadata' => ['::ffff:0:a9fe:a9fe'];
        yield 'IPv4-translated private, dotted' => ['::ffff:0:10.0.0.1'];
        yield 'NAT64 private' => ['64:ff9b::a00:1'];
        yield 'NAT64 metadata, written out' => ['0064:ff9b:0000:0000:0000:0000:a9fe:a9fe'];
        yield 'NAT64 multicast' => ['64:ff9b::e000:1'];
        yield 'local-use NAT64 private' => ['64:ff9b:1::a00:1'];
        yield 'local-use NAT64, end of the range' => ['64:ff9b:1:ffff:ffff:ffff:ffff:ffff'];
        yield 'site-local' => ['fec0::1'];
        yield 'site-local, end of the range' => ['feff:ffff::1'];
        yield 'IPv6 multicast, global scope' => ['ff0e::1'];
        yield 'SRv6' => ['5f00::1'];
        yield 'IPv6 documentation (3fff::/20)' => ['3fff::1'];
        yield 'IPv6 documentation (3fff::/20), end of the range' => ['3fff:fff:ffff::1'];
        yield 'discard' => ['100::1'];
        yield 'outside global unicast, below it' => ['1fff:ffff::1'];
        yield 'outside global unicast, above it' => ['4000::1'];
        yield 'outside global unicast, reserved' => ['fe00::1'];
        yield 'SRv6, end of the range' => ['5f00:ffff::1'];
        yield 'beside NAT64' => ['64:ff9b:2::1'];
        yield 'IPv4-mapped multicast' => ['::ffff:224.0.0.1'];
        yield '6to4 of loopback' => ['2002:7f00:1::1'];
        yield '6to4 of a public address' => ['2002:808:808::1'];
        yield 'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'];
        yield 'a zone' => ['fe80::1%eth0'];
        yield 'not an address' => ['not an address'];
        yield 'a name' => ['example.org'];
        yield 'empty' => [''];
    }

    #[DataProvider('notPublic')]
    public function testEveryOtherAddressIsNot(string $address): void
    {
        self::assertFalse(PublicAddress::is($address));
    }
}
