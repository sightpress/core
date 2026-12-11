<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Proxy;

use Psr\Clock\ClockInterface;
use SightPress\Core\Tenant\TenantConfig;

/**
 * What `system:check` says about proxies (gap 5, ADR-0102): which ones are trusted, and a warning when requests
 * recently came with forwarding headers from a private or local address that isn't listed ({@see ProxyHints}). Behind
 * such a proxy every visitor seems to come from the proxy, so they share one rate limit.
 */
final readonly class TrustedProxyReport
{
    /** How long a sighting stays worth a warning, in seconds. */
    public const int RECENT = 7 * 86400;

    public function __construct(
        private TenantConfig $config,
        private ProxyHints $hints,
        private ClockInterface $clock,
    ) {
    }

    public function describe(): string
    {
        $listed = $this->config->trustedProxies->listed ?? [];

        return $listed === []
            ? 'No proxy is trusted: each visitor\'s address is the one the web server gives PHP.'
            : sprintf('Forwarding headers are believed only from %s.', implode(', ', $listed));
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        $seen = $this->hints->latest();
        if ($seen === null
            || $this->clock->now()->getTimestamp() - $seen['seen_at']->getTimestamp() > self::RECENT
            || ($this->config->trustedProxies?->contains($seen['address']) ?? false)) {
            return [];
        }

        return [sprintf(
            'Requests came through a proxy at %s (last on %s UTC) that isn\'t in trusted_proxies, so every visitor seemed to come from that address and shared one rate limit. If it is your load balancer or CDN, add it to trusted_proxies in config/tenant.php.',
            $seen['address'],
            $seen['seen_at']->format('Y-m-d H:i'),
        )];
    }
}
