<?php

declare(strict_types=1);

namespace SightPress\Core\Assistant\Http;

use SightPress\Core\Assistant\AssistantError;
use SightPress\Core\Infrastructure\Http\HostResolver;
use SightPress\Core\Infrastructure\Http\OutboundAddress;
use SightPress\Core\Infrastructure\Http\OutboundRequestRefused;
use SightPress\Core\Infrastructure\Http\PublicAddress;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\TenantConfig;

/**
 * Checks where the assistant may send a request (SSRF guard, ADR-0040), reading the address the way the HTTP client
 * does ({@see OutboundAddress}): HTTPS only (plain HTTP only in the `dev`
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
        try {
            $address = OutboundAddress::of($url, null);
        } catch (OutboundRequestRefused) {
            throw new EndpointRefused(new Message('The assistant’s address must be a full web address, such as https://ai.example.org/v1.'));
        }
        $host = $address->host;
        if ($address->credentials) {
            throw new EndpointRefused(new Message('The assistant’s address must not contain a user name or password. Put the key in the key field instead.'));
        }
        if ($address->scheme === 'http' && $this->config->environment !== Environment::Dev) {
            throw new EndpointRefused(new Message('The assistant’s address must start with https://, so the key and your content are encrypted on the way.'));
        }
        if ($this->config->assistant->allowPrivateHosts) {
            return [];
        }
        $addresses = $this->resolver->addresses(rtrim($host, '.'));
        if ($addresses === []) {
            throw new EndpointRefused(new Message('The assistant’s address can’t be found: there is no server called {host}.', ['host' => $host]));
        }
        foreach ($addresses as $address) {
            if (!PublicAddress::is($address)) {
                throw new EndpointRefused(new Message(
                    'The assistant’s address {host} is on a private or local network, which isn’t allowed. Your hosting provider can allow it with the tenant setting assistant.allow_private_hosts.',
                    ['host' => $host],
                ));
            }
        }

        return [$host => $addresses[0]];
    }
}
