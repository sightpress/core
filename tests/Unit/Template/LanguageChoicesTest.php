<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\LanguageChoices;

#[CoversClass(LanguageChoices::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
final class LanguageChoicesTest extends TestCase
{
    public function testOneRegionPerLanguageIsAPlainList(): void
    {
        self::assertSame(['en-GB' => 'British English', 'pt-PT' => 'Português europeu'], LanguageChoices::of(['en-GB', 'pt-PT']));
        self::assertSame([], LanguageChoices::of([]));
    }

    public function testRegionsAreGroupedUnderTheirLanguage(): void
    {
        self::assertSame([
            'English' => ['en-GB' => 'British English', 'en-US' => 'American English'],
            'Português' => ['pt-PT' => 'Português europeu'],
        ], LanguageChoices::of(['en-GB', 'pt-PT', 'en-US']));
    }
}
