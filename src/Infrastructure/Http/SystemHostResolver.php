<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Http;

/**
 * Resolves host names with the system resolver: IPv4 (`gethostbynamel()`) and IPv6 (`AAAA` records). A host
 * written as an address is returned as it is. A host that ends in a number is an IPv4 address in another form
 * (`2130706433`, `0x7f.1`, `0177.0.0.1`, `127.1`), as browsers and curl read it: it is turned into the usual four
 * numbers, never asked of DNS, and a host that ends in a number but isn't a valid address has none.
 */
final readonly class SystemHostResolver implements HostResolver
{
    public function addresses(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (self::endsInANumber($host)) {
            $address = self::ipv4($host);

            return $address === null ? [] : [$address];
        }
        $addresses = gethostbynamel($host);
        $addresses = $addresses === false ? [] : $addresses;
        $records = @dns_get_record($host, DNS_AAAA);
        foreach ($records === false ? [] : $records as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Whether the last label is a number (WHATWG URL Standard), which makes the whole host an IPv4 address.
     */
    public static function endsInANumber(string $host): bool
    {
        $labels = explode('.', $host);
        if (end($labels) === '' && count($labels) > 1) {
            array_pop($labels);
        }
        $last = (string) end($labels);

        return preg_match('/^(?:\d+|0x[0-9a-f]*)$/i', $last) === 1;
    }

    /**
     * Reads an IPv4 address in any of the forms the WHATWG URL Standard (and `inet_aton()`) accepts: one to four
     * parts, each decimal, octal (leading `0`) or hexadecimal (`0x`), the last filling the bytes left.
     */
    public static function ipv4(string $host): ?string
    {
        $parts = explode('.', $host);
        if (end($parts) === '' && count($parts) > 1) {
            array_pop($parts);
        }
        if (count($parts) > 4) {
            return null;
        }
        $numbers = [];
        foreach ($parts as $part) {
            $number = self::number($part);
            if ($number === null) {
                return null;
            }
            $numbers[] = $number;
        }
        $last = (int) array_pop($numbers);
        foreach ($numbers as $number) {
            if ($number > 255) {
                return null;
            }
        }
        if ($last >= 256 ** (4 - count($numbers))) {
            return null;
        }
        $value = $last;
        foreach ($numbers as $index => $number) {
            $value += $number * 256 ** (3 - $index);
        }

        return long2ip($value);
    }

    private static function number(string $part): ?int
    {
        if ($part === '') {
            return null;
        }
        $base = 10;
        if (preg_match('/^0x/i', $part) === 1) {
            $part = substr($part, 2);
            $base = 16;
        } elseif (strlen($part) > 1 && $part[0] === '0') {
            $part = substr($part, 1);
            $base = 8;
        }
        if ($part === '') {
            return 0;
        }
        $digits = ['10' => '/^\d+$/', '16' => '/^[0-9a-f]+$/i', '8' => '/^[0-7]+$/'][(string) $base];
        if (preg_match($digits, $part) !== 1 || strlen(ltrim($part, '0')) > 12) {
            return null;
        }

        return (int) base_convert($part, $base, 10);
    }
}
