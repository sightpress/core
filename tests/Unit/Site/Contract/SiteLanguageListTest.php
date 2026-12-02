<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Site\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Site\Contract\SiteLanguageList;
use SightPress\Core\Tests\Support\PageFixture;

#[CoversClass(SiteLanguageList::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure\Crypto')]
final class SiteLanguageListTest extends TestCase
{
    public function testModulesSeeTheSitesLanguagesTheDefaultFirst(): void
    {
        $two = new SiteLanguageList(PageFixture::site(['pt-PT', 'en-GB']));
        $one = new SiteLanguageList(PageFixture::site(['en-GB']));

        self::assertSame([true, ['pt-PT', 'en-GB'], 'pt-PT'], [$two->isMultilingual(), $two->locales(), $two->default()]);
        self::assertSame([false, ['en-GB'], 'en-GB'], [$one->isMultilingual(), $one->locales(), $one->default()]);
    }
}
