<?php

declare(strict_types=1);

namespace SightPress\Core\Assistant\Http;

use SightPress\Core\Assistant\AssistantError;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\TenantConfig;

/**
 * Checks where the assistant may send a request (SSRF guard, ADR-0040): HTTPS only (plain HTTP only in the `dev`
 * environment), no user name or password in the address, and, unless the tenant sets
 * `assistant.allow_private_hosts`, only hosts whose every address is public: private, loopback, link-local and
 * reserved addresses are refused. The checked address is then the one connected to, so a name can't resolve to a
 * public address for the check and a private one for the request.
 */
final readonly class EndpointGuard
{
    public function __construct(
        private TenantConfig $config,
        private HostResolver $resolver,
    ) {
    }

    /**
     * Why the assistant may not use the address, in plain words, or null when it may.
     */
    public function problem(string $url): ?string
    {
        $reason = $this->reason($url);

        return $reason === null ? null : AssistantError::english($reason);
    }

    /**
     * Why the assistant may not use the address, to show in the person's language, or null when it may.
     */
    public function reason(string $url): ?Message
    {
        try {
            $this->check($url);
        } catch (EndpointRefused $refused) {
            return $refused->reason;
        }

        return null;
    }

    /**
     * @return array<string, string> host => the address to connect to; empty when private hosts are allowed
     *
     * @throws EndpointRefused when the assistant may not use the address
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($parts === false || $host === '' || !in_array($scheme, ['https', 'http'], true)) {
            throw new EndpointRefused(new Message('The assistant’s address must be a full web address, such as https://ai.example.org/v1.'));
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new EndpointRefused(new Message('The assistant’s address must not contain a user name or password. Put the key in the key field instead.'));
        }
        if ($scheme === 'http' && $this->config->environment !== Environment::Dev) {
            throw new EndpointRefused(new Message('The assistant’s address must start with https://, so the key and your content are encrypted on the way.'));
        }
        if ($this->config->assistant->allowPrivateHosts) {
            return [];
        }
        $addresses = $this->resolver->addresses($host);
        if ($addresses === []) {
            throw new EndpointRefused(new Message('The assistant’s address can’t be found: there is no server called {host}.', ['host' => $host]));
        }
        foreach ($addresses as $address) {
            if (!self::isPublic($address)) {
                throw new EndpointRefused(new Message(
                    'The assistant’s address {host} is on a private or local network, which isn’t allowed. Your hosting provider can allow it with the tenant setting assistant.allow_private_hosts.',
                    ['host' => $host],
                ));
            }
        }

        return [$host => $addresses[0]];
    }

    /**
     * IPv6 prefixes that carry an IPv4 address in their last four bytes: IPv4-mapped `::ffff:0:0/96`, IPv4-compatible
     * `::/96` (so `::` and `::1` are 0.0.0.0 and 0.0.0.1, never public), IPv4-translated `::ffff:0:0:0/96` and
     * NAT64 `64:ff9b::/96`. Such an address is public only when its IPv4 address is.
     */
    private const array EMBEDDING = [
        "\0\0\0\0\0\0\0\0\0\0\xff\xff",
        "\0\0\0\0\0\0\0\0\0\0\0\0",
        "\0\0\0\0\0\0\0\0\xff\xff\0\0",
        "\0\x64\xff\x9b\0\0\0\0\0\0\0\0",
    ];

    /**
     * Whether an address is on the public internet. Works on the address's bytes, so every spelling of an address is
     * the same address, and an IPv6 address that carries an IPv4 one is checked as that IPv4 address.
     */
    public static function isPublic(string $address): bool
    {
        $bytes = @inet_pton($address);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 4) {
            return self::isPublicIpv4($bytes);
        }
        foreach (self::EMBEDDING as $prefix) {
            if (str_starts_with($bytes, $prefix)) {
                return self::isPublicIpv4(substr($bytes, 12));
            }
        }
        // Any other IPv6 address only inside global unicast 2000::/3 (so never multicast, site-local, unique local,
        // link-local, local-use NAT64 64:ff9b:1::/48, SRv6 5f00::/16 or discard 100::/64), and not documentation
        // 3fff::/20.
        if ((ord($bytes[0]) & 0xe0) !== 0x20 || (str_starts_with($bytes, "\x3f\xff") && ord($bytes[2]) < 0x10)) {
            return false;
        }

        return filter_var((string) inet_ntop($bytes), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    private static function isPublicIpv4(string $bytes): bool
    {
        // PHP's table leaves multicast 224.0.0.0/4 out of its reserved ranges.
        return (ord($bytes[0]) & 0xf0) !== 0xe0
            && filter_var((string) inet_ntop($bytes), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
