<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Theme\EmptyCorePartials;

#[CoversClass(EmptyCorePartials::class)]
final class EmptyCorePartialsTest extends TestCase
{
    public function testCorePartialsAreEmptyAndNeverChange(): void
    {
        $loader = new EmptyCorePartials();

        self::assertTrue($loader->exists('@seo/head.html.twig'));
        self::assertFalse($loader->exists('layouts/default.html.twig'));
        self::assertSame(['', '@seo/head.html.twig'], [$loader->getSourceContext('@seo/head.html.twig')->getCode(), $loader->getSourceContext('@seo/head.html.twig')->getName()]);
        self::assertSame('@page/blocks.html.twig', $loader->getCacheKey('@page/blocks.html.twig'));
        self::assertTrue($loader->isFresh('@page/blocks.html.twig', 0));
    }
}
