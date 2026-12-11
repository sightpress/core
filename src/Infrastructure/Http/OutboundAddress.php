<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Http;

use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\HttpClientTrait;

/**
 * Where a request would really go (H-1.6): the address read the way the HTTP client itself reads it (Symfony's
 * parser, with the same handling of `base_uri`, international names, backslashes and control characters), so the
 * host {@see OutboundHttp} checks is the host it connects to.
 *
 * @internal
 */
final class OutboundAddress
{
    use HttpClientTrait;

    /**
     * @param 'http'|'https' $scheme
     */
    private function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly bool $credentials,
    ) {
    }

    /**
     * @param string      $url  an absolute address, or one relative to $base
     * @param string|null $base the client's `base_uri`
     *
     * @throws OutboundRequestRefused when it isn't a web address with a host
     */
    public static function of(string $url, ?string $base): self
    {
        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $scheme) === 1 && !in_array(strtolower($scheme[1]), ['http', 'https'], true)) {
            throw OutboundRequestRefused::notAWebAddress('');
        }
        try {
            $parts = self::resolveUrl(self::parseUrl($url), $base === null ? null : self::parseUrl($base));
        } catch (InvalidArgumentException) {
            throw OutboundRequestRefused::notAWebAddress('');
        }
        $authority = is_string($parts['authority'] ?? null) ? substr($parts['authority'], 2) : '';
        $at = strrpos($authority, '@');
        $hostAndPort = $at === false ? $authority : substr($authority, $at + 1);
        if (preg_match('/^(\[[0-9a-f:.]+\]|[^:\[\]]+)(?::(\d+))?$/i', $hostAndPort, $match) !== 1) {
            throw OutboundRequestRefused::notAWebAddress('');
        }
        $scheme = $parts['scheme'] === 'http:' ? 'http' : 'https';
        $port = isset($match[2]) ? (int) $match[2] : ($scheme === 'http' ? 80 : 443);

        return new self($scheme, strtolower(trim($match[1], '[]')), $port, $at !== false);
    }
}
