<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\ModuleAssets;

#[CoversClass(ModuleAssets::class)]
final class ModuleAssetsTest extends TestCase
{
    public function testFindsTheFolderOfAModuleThatIsOn(): void
    {
        $assets = new ModuleAssets(['acme.events' => '/srv/acme/events/assets'], ['acme.events' => '1.2.0']);

        self::assertSame('/srv/acme/events/assets', $assets->folder('acme.events'));
        self::assertNull($assets->folder('acme.other'));
    }

    public function testTheVersionNamesEveryModuleInOrder(): void
    {
        $assets = new ModuleAssets(['b' => '/b', 'a' => '/a'], ['b' => 'abc', 'a' => '1.0.0']);

        self::assertSame('a@1.0.0,b@abc', $assets->version());
        self::assertSame('', new ModuleAssets()->version(), 'sites without module files keep their addresses');
    }
}
