<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Http;

use LogicException;
use Psr\Container\ContainerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Every outgoing request goes through here (GD-1, ADR-0075, H-1.6): it wraps the tenant's one HTTP client
 * (ADR-0040) and refuses, before anything is sent:
 *
 * - an address that isn't `http://` or `https://` with a host, read the way the client reads it
 *   ({@see OutboundAddress}), or that holds a user name or password;
 * - a host that {@see OutboundHosts} doesn't allow;
 * - for a third party (any host but the operator's own services): a port other than 80 or 443, a name that doesn't
 *   resolve, or one with any address that isn't public ({@see PublicAddress});
 * - for the operator's own services, which may be on a private network: a port kept for another kind of service
 *   ({@see BLOCKED_PORTS});
 * - a request that names its own proxy.
 *
 * A third party's name is resolved once and the request is sent to the address that was checked (`resolve`), so a
 * name can't answer with a public address for the check and a private one for the request (DNS rebinding).
 * Redirects are never followed, so a declared host can't send the request on to one that isn't. The callers keep
 * their own rules on top (the assistant's endpoint check, timeouts and retries).
 */
final readonly class OutboundHttp implements HttpClientInterface
{
    /** The container id of the tenant's client without the allow-list, for the server's own checks. */
    public const string INNER = 'sightpress.http.inner';

    /**
     * Hosts every site and the tenant may call: Cloudflare's API, which `site:storage:provision` uses to make R2
     * buckets (AWS is reached through its own SDK).
     */
    public const array TENANT_HOSTS = ['api.cloudflare.com'];

    /** The ports a third party is reached on. */
    public const array THIRD_PARTY_PORTS = [80, 443];

    /**
     * Ports of other kinds of service (mail, file transfer, remote shells, DNS …), which even the operator's own
     * services are never reached on: the "bad ports" of the WHATWG Fetch Standard.
     */
    public const array BLOCKED_PORTS = [
        0, 1, 7, 9, 11, 13, 15, 17, 19, 20, 21, 22, 23, 25, 37, 42, 43, 53, 69, 77, 79, 87, 95, 101, 102, 103, 104, 109,
        110, 111, 113, 115, 117, 119, 123, 135, 137, 139, 143, 161, 179, 389, 427, 465, 512, 513, 514, 515, 526, 530,
        531, 532, 540, 548, 554, 556, 563, 587, 601, 636, 989, 990, 993, 995, 1719, 1720, 1723, 2049, 3659, 4045, 4190,
        5060, 5061, 6000, 6566, 6665, 6666, 6667, 6668, 6669, 6679, 6697, 10080,
    ];

    /**
     * @param string|null $baseUri the `base_uri` given to {@see withOptions()}, which relative addresses go to
     */
    public function __construct(
        private HttpClientInterface $client,
        private OutboundHosts $hosts,
        private HostResolver $resolver,
        private ?string $baseUri = null,
    ) {
    }

    /**
     * @param array<mixed> $options
     *
     * @throws OutboundRequestRefused when the address may not be reached
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $baseUri = $options['base_uri'] ?? $this->baseUri;
        $address = OutboundAddress::of($url, is_string($baseUri) ? $baseUri : null);
        $host = $address->host;
        if ($address->credentials) {
            throw OutboundRequestRefused::withCredentials($host);
        }
        if (!$this->hosts->allows($host)) {
            throw new OutboundRequestRefused($host);
        }
        if (($options['proxy'] ?? null) !== null) {
            throw OutboundRequestRefused::proxy($host);
        }
        if ($this->hosts->isOwn($host)) {
            if (in_array($address->port, self::BLOCKED_PORTS, true)) {
                throw OutboundRequestRefused::port($host, $address->port);
            }

            // This is the guard: the host is the site's own and its port isn't blocked, and redirects are not followed.
            /** @psalm-suppress TaintedInput */
            return $this->client->request($method, $url, ['max_redirects' => 0] + $options);
        }
        if (!in_array($address->port, self::THIRD_PARTY_PORTS, true)) {
            throw OutboundRequestRefused::port($host, $address->port);
        }
        $addresses = $this->resolver->addresses(rtrim($host, '.'));
        if ($addresses === []) {
            throw OutboundRequestRefused::unknownHost($host);
        }
        foreach ($addresses as $resolved) {
            if (!PublicAddress::is($resolved)) {
                throw OutboundRequestRefused::privateAddress($host);
            }
        }
        $pin = filter_var($host, FILTER_VALIDATE_IP) === false ? [$host => $addresses[0]] : [];

        // This is the guard: every address the host resolves to is public, the connection is pinned to the one that
        // was checked, and redirects are not followed.
        /** @psalm-suppress TaintedInput */
        return $this->client->request($method, $url, ['max_redirects' => 0, 'resolve' => $pin] + $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<mixed> $options
     *
     * @throws OutboundRequestRefused when the options name a proxy
     */
    public function withOptions(array $options): static
    {
        if (($options['proxy'] ?? null) !== null) {
            throw OutboundRequestRefused::proxy('');
        }
        $baseUri = $options['base_uri'] ?? null;

        return new static(
            $this->client->withOptions(['max_redirects' => 0] + $options),
            $this->hosts,
            $this->resolver,
            is_string($baseUri) ? $baseUri : $this->baseUri,
        );
    }

    /**
     * The tenant's client without the allow-list ({@see INNER}).
     */
    public static function inner(ContainerInterface $container): HttpClientInterface
    {
        $client = $container->get(self::INNER);

        return $client instanceof HttpClientInterface ? $client : throw new LogicException(sprintf('Service %s is not an HTTP client.', self::INNER));
    }

    public function hosts(): OutboundHosts
    {
        return $this->hosts;
    }
}
