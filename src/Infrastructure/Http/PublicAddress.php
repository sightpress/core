<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Http;

/**
 * Whether an IP address is on the public internet (ADR-0040, ADR-0075, ADR-0106, H-1.6): private, loopback,
 * link-local (the cloud metadata addresses `169.254.169.254` and `fd00:ec2::254` among them), shared, reserved,
 * documentation, multicast and unique local addresses aren't.
 *
 * The check works on the address's bytes (`inet_pton()`), so every spelling of an address is the same address. An
 * IPv6 address that carries an IPv4 one is checked as that IPv4 address: IPv4-mapped `::ffff:0:0/96`, IPv4-compatible
 * `::/96` (which makes `::` and `::1` 0.0.0.0 and 0.0.0.1, never public), IPv4-translated `::ffff:0:0:0/96` and
 * NAT64 `64:ff9b::/96`. Any other IPv6 address is public only inside global unicast `2000::/3`, so multicast
 * `ff00::/8`, site-local `fec0::/10`, unique local, link-local, local-use NAT64 `64:ff9b:1::/48`, SRv6 `5f00::/16`
 * and discard `100::/64` never are; inside it, documentation `3fff::/20` isn't either, besides those PHP's own table
 * refuses (6to4 `2002::/16`, `2001::/23` with Teredo, documentation `2001:db8::/32`).
 */
final class PublicAddress
{
    /**
     * IPv6 prefixes that carry an IPv4 address in their last four bytes.
     */
    private const array EMBEDDING = [
        "\0\0\0\0\0\0\0\0\0\0\xff\xff",
        "\0\0\0\0\0\0\0\0\0\0\0\0",
        "\0\0\0\0\0\0\0\0\xff\xff\0\0",
        "\0\x64\xff\x9b\0\0\0\0\0\0\0\0",
    ];

    public static function is(string $address): bool
    {
        $bytes = @inet_pton($address);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 4) {
            return self::ipv4($bytes);
        }
        foreach (self::EMBEDDING as $prefix) {
            if (str_starts_with($bytes, $prefix)) {
                return self::ipv4(substr($bytes, 12));
            }
        }
        // Global unicast 2000::/3 only, and not documentation 3fff::/20.
        if ((ord($bytes[0]) & 0xe0) !== 0x20 || (str_starts_with($bytes, "\x3f\xff") && ord($bytes[2]) < 0x10)) {
            return false;
        }

        return filter_var((string) inet_ntop($bytes), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    private static function ipv4(string $bytes): bool
    {
        return (ord($bytes[0]) & 0xf0) !== 0xe0
            && filter_var((string) inet_ntop($bytes), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
