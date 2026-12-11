<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Http;

use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * A request {@see OutboundHttp} refused before sending anything (GD-1, H-1.6): to a host that no third party the site
 * uses declares, or to an address it may not reach. It is a transport error, so code that already handles an
 * unreachable service handles it too; its message names the host only, never what was sent.
 */
final class OutboundRequestRefused extends TransportException
{
    /**
     * @param string      $host   the host asked for; empty when the address has none
     * @param string|null $reason why, after "The request to … was refused: "; by default, that no service declares it
     */
    public function __construct(public readonly string $host, ?string $reason = null)
    {
        parent::__construct(sprintf(
            'The request to %s was refused: %s',
            $host === '' ? 'an address without a host' : $host,
            $reason ?? 'no service the site uses declares this address. Set up and turn on the feature that needs it, or ask whoever runs the site to allow it.',
        ));
    }

    public static function notAWebAddress(string $host): self
    {
        return new self($host, 'only web addresses (http:// or https://) with a host may be used.');
    }

    public static function withCredentials(string $host): self
    {
        return new self($host, 'the address holds a user name or password. Send them in a header instead.');
    }

    public static function port(string $host, int $port): self
    {
        return new self($host, sprintf('port %d isn\'t allowed. Third-party services are reached on ports 80 and 443 only, and ports kept for other kinds of service (such as mail) never.', $port));
    }

    public static function proxy(string $host): self
    {
        return new self($host, 'a request may not choose its own proxy. Whoever runs the server sets the proxy for every request.');
    }

    public static function unknownHost(string $host): self
    {
        return new self($host, sprintf('there is no server called %s.', $host));
    }

    public static function privateAddress(string $host): self
    {
        return new self($host, 'it is on a private or local network. Only the operator\'s own services may be there, and a third party\'s address must be public.');
    }
}
