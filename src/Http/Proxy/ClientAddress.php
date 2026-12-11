<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Proxy;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The one place that says who sent a request (gap 5, ADR-0102): the visitor's address that
 * {@see TrustedProxyMiddleware} worked out, behind a trusted proxy too, else the address PHP was given
 * (`REMOTE_ADDR`). Rate limits, analytics and every other reader of the address use it.
 */
final readonly class ClientAddress
{
    public const string ATTRIBUTE = 'sightpress.client_address';

    /** For a request that names no address (a test, a command). */
    public const string UNKNOWN = 'unknown';

    /**
     * The visitor's address, or "unknown".
     */
    public static function of(ServerRequestInterface $request): string
    {
        $address = $request->getAttribute(self::ATTRIBUTE) ?? $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : self::UNKNOWN;
    }

    /**
     * The visitor's address as rate limits count it: an IPv6 address by its /64 network, because one home or phone
     * gets a whole /64 and could otherwise use a new address for every try; an IPv4 address as it is.
     */
    public static function forLimits(ServerRequestInterface $request): string
    {
        return self::limitKey(self::of($request));
    }

    public static function limitKey(string $address): string
    {
        $binary = TrustedProxies::binary($address);
        if ($binary === null) {
            return $address;
        }
        if (strlen($binary) === 4) {
            return (string) inet_ntop($binary);
        }

        return inet_ntop(TrustedProxies::prefix($binary, 64)) . '/64';
    }
}
