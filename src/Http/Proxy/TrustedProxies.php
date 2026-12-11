<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Proxy;

use SightPress\Core\Tenant\TenantConfigException;

/**
 * The proxies whose forwarding headers SightPress believes (`trusted_proxies` in `config/tenant.php`, gap 5,
 * ADR-0102): a list of IP addresses and ranges, empty by default, checked when SightPress starts.
 *
 * ```php
 * 'trusted_proxies' => ['10.0.0.0/8', '2001:db8::1'],
 * ```
 *
 * Only a request that reaches PHP from one of these may say who the visitor is and how they came
 * ({@see TrustedProxyMiddleware}); from anywhere else those headers are ignored, because anyone can send them.
 */
final readonly class TrustedProxies
{
    /**
     * @param list<array{string, int}> $ranges each range's address in binary and its prefix length in bits
     * @param list<string>             $listed what the tenant wrote, for messages
     */
    private function __construct(private array $ranges = [], public array $listed = [])
    {
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * @param mixed $value `trusted_proxies`
     *
     * @throws TenantConfigException
     */
    public static function fromConfig(mixed $value): self
    {
        if ($value === null) {
            return self::none();
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new TenantConfigException('Tenant setting "trusted_proxies" must be a list of IP addresses or ranges, for example [\'10.0.0.0/8\', \'192.0.2.10\'].');
        }
        $ranges = [];
        $listed = [];
        foreach ($value as $entry) {
            $range = is_string($entry) ? self::range(trim($entry)) : null;
            if ($range === null) {
                throw new TenantConfigException(sprintf(
                    'Tenant setting "trusted_proxies" lists "%s", which is not an IP address or range. Write an address like 192.0.2.10 or a range like 10.0.0.0/8 or 2001:db8::/32.',
                    is_scalar($entry) ? (string) $entry : get_debug_type($entry),
                ));
            }
            $ranges[] = $range;
            $listed[] = trim((string) $entry);
        }

        return new self($ranges, $listed);
    }

    public function isEmpty(): bool
    {
        return $this->ranges === [];
    }

    /**
     * Whether the address is one of the trusted proxies.
     */
    public function contains(string $address): bool
    {
        $binary = self::binary($address);
        if ($binary === null) {
            return false;
        }
        foreach ($this->ranges as [$network, $bits]) {
            if (strlen($network) === strlen($binary) && self::prefix($binary, $bits) === $network) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{string, int}|null
     */
    private static function range(string $entry): ?array
    {
        $parts = explode('/', $entry, 2);
        $address = $parts[0];
        $bits = $parts[1] ?? null;
        $binary = self::binary($address);
        if ($binary === null) {
            return null;
        }
        $max = strlen($binary) * 8;
        if ($bits === null) {
            return [$binary, $max];
        }
        if (preg_match('/^\d{1,3}$/', $bits) !== 1 || (int) $bits > $max) {
            return null;
        }

        return [self::prefix($binary, (int) $bits), (int) $bits];
    }

    /**
     * The address in binary (4 bytes for IPv4, 16 for IPv6; an IPv4 address written as IPv6 counts as IPv4).
     */
    public static function binary(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $binary = (string) inet_pton($address);
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($binary, 12);
        }

        return $binary;
    }

    /**
     * The first `$bits` bits of the address, the rest set to zero.
     */
    public static function prefix(string $binary, int $bits): string
    {
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        $kept = substr($binary, 0, $bytes);
        if ($rest > 0) {
            $kept .= chr(ord($binary[$bytes]) & (0xFF << (8 - $rest)) & 0xFF);
        }

        return str_pad($kept, strlen($binary), "\0");
    }
}
