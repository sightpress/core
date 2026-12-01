<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Theme\ThemeBlockColours;
use SightPress\Core\Theme\ThemeLoader;

#[CoversClass(ThemeBlockColours::class)]
#[UsesNamespace('SightPress\Core')]
final class ThemeBlockColoursTest extends TestCase
{
    public function testNamesTheBackgroundsAColourIsHardToSeeOn(): void
    {
        $colours = new ThemeBlockColours(new ThemeLoader()->load(TemplatePaths::defaultTheme()));

        self::assertSame(['light-base', 'light-surface', 'light-muted', 'dark-accent'], $colours->hardToSeeOn('#ffffff'));
        self::assertSame(['dark-base', 'dark-surface', 'dark-muted', 'light-accent'], $colours->hardToSeeOn('#000000'));
    }
}
