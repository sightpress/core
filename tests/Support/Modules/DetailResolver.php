<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Modules;

use DateTimeImmutable;
use RuntimeException;
use SightPress\Module\Placeholder\PlaceholderContext;
use SightPress\Module\Placeholder\PlaceholderResolver;

/**
 * Placeholders of every kind of value, one that fails and one about the reader.
 */
final class DetailResolver implements PlaceholderResolver
{
    public function resolve(string $name, PlaceholderContext $context): string|int|float|DateTimeImmutable|null
    {
        return match ($name) {
            'acme.seats' => 1234,
            'acme.price' => 12.5,
            'acme.opens' => new DateTimeImmutable('2026-12-24 22:30:00 UTC'),
            'acme.map' => 'https://maps.example/a?b=c&d',
            'acme.evil' => 'javascript:alert(1)//"><script>alert(2)</script>[x](y)',
            'acme.reader' => 'account ' . ($context->viewerId() ?? 'nobody') . ' in ' . $context->locale(),
            'acme.who' => 'account ' . ($context->viewerId() ?? 'nobody'),
            'acme.fails' => throw new RuntimeException('secret'),
            default => null,
        };
    }
}
