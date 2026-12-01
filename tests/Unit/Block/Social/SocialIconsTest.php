<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Social;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Social\SocialIcons;
use SightPress\Core\Content\BlockIconCatalogue;

#[CoversClass(SocialIcons::class)]
#[UsesNamespace('SightPress\Core')]
final class SocialIconsTest extends TestCase
{
    public function testEveryIconFileIsUsableAndHasABrandColourCheckedOnADay(): void
    {
        $catalogue = new BlockIconCatalogue(SocialIcons::all());
        $files = array_map(static fn (string $file): string => basename($file, '.svg'), self::svgFiles());
        $names = array_map(strval(...), array_keys($catalogue->all()));
        sort($files);
        sort($names);

        self::assertSame($files, $names, 'no icon without an entry, and no entry without an icon');
        foreach (SocialIcons::brands() as $name => $brand) {
            self::assertNotNull($catalogue->svg($name), $name);
            self::assertSame($brand['colour'], $catalogue->get($name)?->brandColour);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $brand['checked'], $name);
            self::assertStringStartsWith('https://', $brand['source'], $name);
        }
        self::assertFileExists(dirname(__DIR__, 4) . '/resources/icons/social/LICENSE');
        self::assertSame('instagram', $catalogue->forUrl('https://www.instagram.com/library')?->name);
        self::assertNull($catalogue->forUrl('https://notx.com/library'), 'never a wrong logo');
    }

    /**
     * @return list<string>
     */
    private static function svgFiles(): array
    {
        $files = glob(dirname(__DIR__, 4) . '/resources/icons/social/*.svg');

        return $files === false ? [] : $files;
    }
}
