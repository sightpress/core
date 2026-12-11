<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Http;

use Closure;

/**
 * The hosts the site may send requests to (GD-1): those the third parties it uses right now declare
 * ({@see \SightPress\Module\Privacy\ProcessorDeclaration::$hosts}) and the operator's own services (storage, a
 * private AI server). Read when a request is made, so turning a feature on or off changes it at once.
 *
 * A pattern is a host name (`api.example.org`) or `*.` and a domain (`*.example.org`), which matches every subdomain
 * but not the domain itself.
 *
 * The operator's own services ({@see OutboundHostSource}) are also listed in {@see isOwn()}: they may be on a private
 * network and on any port. Every other host is a third party's, which {@see OutboundHttp} reaches only on a public
 * address and the usual ports (H-1.6).
 */
final readonly class OutboundHosts
{
    /**
     * @param Closure(): iterable<string>      $patterns every host the site may call
     * @param (Closure(): iterable<string>)|null $own   those of them that are the operator's own services
     */
    public function __construct(private Closure $patterns, private ?Closure $own = null)
    {
    }

    /**
     * @param list<string> $patterns
     * @param list<string> $own      the operator's own services among them
     */
    public static function of(array $patterns, array $own = []): self
    {
        return new self(static fn (): array => $patterns, static fn (): array => $own);
    }

    public function allows(string $host): bool
    {
        return self::matches($host, ($this->patterns)());
    }

    /**
     * Whether the host is one of the operator's own services, which may be on a private network.
     */
    public function isOwn(string $host): bool
    {
        return $this->own !== null && self::matches($host, ($this->own)());
    }

    /**
     * @param iterable<string> $patterns
     */
    private static function matches(string $host, iterable $patterns): bool
    {
        $host = strtolower(rtrim($host, '.'));
        if ($host === '') {
            return false;
        }
        foreach ($patterns as $pattern) {
            $pattern = strtolower(rtrim($pattern, '.'));
            if ($pattern === $host || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> every pattern, sorted, each once
     */
    public function patterns(): array
    {
        $patterns = [];
        foreach (($this->patterns)() as $pattern) {
            $patterns[strtolower(rtrim($pattern, '.'))] = true;
        }
        $patterns = array_map(strval(...), array_keys($patterns));
        sort($patterns);

        return $patterns;
    }
}
