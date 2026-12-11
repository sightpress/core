<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Proxy;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Works out who sent a request and how it came, before anything else reads it (gap 5, ADR-0102).
 *
 * Only when the request reaches PHP from a {@see TrustedProxies trusted proxy} are the standard forwarding headers
 * believed: `Forwarded` (RFC 7239), or else `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Host`. The
 * visitor is the first address, from the right, that isn't a trusted proxy; the scheme and host become the ones the
 * visitor used. From anywhere else they are ignored, including a scheme PHP's request was built with from
 * `X-Forwarded-Proto`, and a request with them from a private or local address is noted for `system:check`
 * ({@see ProxyHints}): likely a proxy the tenant forgot to list.
 *
 * The address goes in the {@see ClientAddress::ATTRIBUTE} attribute; read it with {@see ClientAddress}.
 */
final readonly class TrustedProxyMiddleware implements MiddlewareInterface
{
    private const string HOST = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*|\[[0-9A-Fa-f:.]+\])(?::(\d{1,5}))?$/';

    public function __construct(private TrustedProxies $proxies, private ProxyHints $hints)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $remote = is_string($remote) && filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : null;
        $forwarded = $request->hasHeader('Forwarded') || $request->hasHeader('X-Forwarded-For')
            || $request->hasHeader('X-Forwarded-Proto') || $request->hasHeader('X-Forwarded-Host');

        if ($remote === null || !$forwarded || !$this->proxies->contains($remote)) {
            if ($forwarded && $remote !== null && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                $this->hints->saw($remote);
            }
            if ($request->hasHeader('X-Forwarded-Proto')) {
                $request = $request->withUri(self::withScheme($request->getUri(), self::serverScheme($request)), true);
            }

            return $handler->handle($remote === null ? $request : $request->withAttribute(ClientAddress::ATTRIBUTE, $remote));
        }

        [$hops, $protos, $hosts] = $request->hasHeader('Forwarded') ? self::forwarded($request) : self::xForwarded($request);
        [$client, $index] = $this->client($hops, $remote);
        $uri = $request->getUri();
        $scheme = self::pick($protos, $index, count($hops));
        $uri = self::withScheme($uri, $scheme !== null && in_array(strtolower($scheme), ['http', 'https'], true) ? strtolower($scheme) : self::serverScheme($request));
        $host = self::pick($hosts, $index, count($hops));
        if ($host !== null && preg_match(self::HOST, $host, $match) === 1) {
            $port = isset($match[1]) ? (int) $match[1] : null;
            $uri = $uri->withHost(strtolower((string) preg_replace('/:\d+$/', '', $host)))->withPort($port !== null && $port > 0 && $port < 65536 ? $port : null);
            $request = $request->withHeader('Host', $uri->getHost() . ($uri->getPort() === null ? '' : ':' . $uri->getPort()));
        }

        return $handler->handle($request->withUri($uri, true)->withAttribute(ClientAddress::ATTRIBUTE, $client));
    }

    /**
     * The visitor's address and its place in the list: from the right, the first that isn't a trusted proxy; the
     * leftmost when every one is; the nearest proxy when an entry isn't an address at all.
     *
     * @param list<string|null> $hops
     *
     * @return array{string, int|null}
     */
    private function client(array $hops, string $remote): array
    {
        $client = $remote;
        $index = null;
        for ($i = count($hops) - 1; $i >= 0; --$i) {
            $hop = $hops[$i];
            if ($hop === null) {
                break;
            }
            $client = $hop;
            $index = $i;
            if (!$this->proxies->contains($hop)) {
                break;
            }
        }

        return [$client, $index];
    }

    /**
     * The proto or host for the visitor: the one at the visitor's place when every hop gave one, else the one the
     * nearest proxy gave.
     *
     * @param list<string> $values
     */
    private static function pick(array $values, ?int $index, int $hops): ?string
    {
        if ($values === []) {
            return null;
        }

        return $index !== null && count($values) === $hops ? $values[$index] : $values[count($values) - 1];
    }

    /**
     * @return array{list<string|null>, list<string>, list<string>}
     */
    private static function forwarded(ServerRequestInterface $request): array
    {
        $hops = [];
        $protos = [];
        $hosts = [];
        foreach (explode(',', $request->getHeaderLine('Forwarded')) as $element) {
            $pairs = [];
            foreach (explode(';', $element) as $pair) {
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $pairs[strtolower(trim($name))] = trim(trim($value), '"');
            }
            if (isset($pairs['for'])) {
                $hops[] = self::address($pairs['for']);
            }
            if (isset($pairs['proto']) && $pairs['proto'] !== '') {
                $protos[] = $pairs['proto'];
            }
            if (isset($pairs['host']) && $pairs['host'] !== '') {
                $hosts[] = $pairs['host'];
            }
        }

        return [$hops, $protos, $hosts];
    }

    /**
     * @return array{list<string|null>, list<string>, list<string>}
     */
    private static function xForwarded(ServerRequestInterface $request): array
    {
        $list = static fn (string $header): array => array_values(array_filter(
            array_map(trim(...), explode(',', $request->getHeaderLine($header))),
            static fn (string $value): bool => $value !== '',
        ));

        return [array_map(self::address(...), $list('X-Forwarded-For')), $list('X-Forwarded-Proto'), $list('X-Forwarded-Host')];
    }

    /**
     * An address from a forwarding header, without brackets or port, or null when it isn't an address.
     */
    private static function address(string $value): ?string
    {
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $value, $match) === 1) {
            $value = $match[1];
        } elseif (substr_count($value, ':') === 1) {
            $value = explode(':', $value)[0];
        }

        return filter_var($value, FILTER_VALIDATE_IP) === false ? null : $value;
    }

    /**
     * The scheme of the connection PHP was given, from the web server alone.
     */
    private static function serverScheme(ServerRequestInterface $request): string
    {
        $server = $request->getServerParams();
        $https = $server['HTTPS'] ?? null;
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return 'https';
        }
        $scheme = $server['REQUEST_SCHEME'] ?? null;

        return is_string($scheme) && strtolower($scheme) === 'https' ? 'https' : 'http';
    }

    private static function withScheme(UriInterface $uri, string $scheme): UriInterface
    {
        if ($uri->getScheme() === $scheme) {
            return $uri;
        }
        $default = ['http' => 80, 'https' => 443];
        $port = $uri->getPort();

        return $uri->withScheme($scheme)->withPort($port === $default[$scheme] ? null : $port);
    }
}
