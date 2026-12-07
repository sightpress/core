<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\PurgeOnChange;
use SightPress\Core\Tests\Support\RecordingPurger;
use SightPress\Module\Event\MenuChanged;
use SightPress\Module\Event\SettingsChanged;

#[CoversClass(PurgeOnChange::class)]
final class PurgeOnChangeTest extends TestCase
{
    public function testWhatShowsOnEveryPagePurgesTheWholeSite(): void
    {
        $purger = new RecordingPurger();
        $listener = new PurgeOnChange($purger);

        $listener(new SettingsChanged(['site.name'], 1));
        $listener(new MenuChanged('main', MenuChanged::ADDED, 1, 2, null, null));

        self::assertSame(2, $purger->sites);
        self::assertSame([], $purger->tags);
        self::assertContains(SettingsChanged::class, PurgeOnChange::EVENTS);
    }
}
