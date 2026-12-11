<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Http;

use SightPress\Core\Infrastructure\Http\HostResolver;
use SightPress\Core\Infrastructure\Http\SystemHostResolver;

/**
 * A host resolver for tests that knows only the names it is given, and never asks DNS. A host written as an IP
 * address (in any form) is read the way {@see SystemHostResolver} reads it.
 */
final readonly class FixedResolver implements HostResolver
{
    /** A public address of the documentation's kind, for tests that need any name to resolve. */
    public const string PUBLIC = '93.184.215.14';

    /**
     * @param array<string, list<string>> $hosts
     * @param list<string>                $others the addresses of every other name
     */
    public function __construct(private array $hosts = [
        'api.anthropic.com' => ['160.79.104.10'],
        'api.openai.com' => ['162.159.140.245'],
        'api.mistral.ai' => ['51.159.0.1'],
        'ai.example.org' => ['93.184.215.14'],
    ], private array $others = [])
    {
    }

    public function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (SystemHostResolver::endsInANumber($host)) {
            $address = SystemHostResolver::ipv4($host);

            return $address === null ? [] : [$address];
        }

        return $this->hosts[$host] ?? $this->others;
    }
}
