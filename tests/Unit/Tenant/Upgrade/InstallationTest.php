<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Tenant\Upgrade;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tenant\Upgrade\Installation;

#[CoversClass(Installation::class)]
final class InstallationTest extends TestCase
{
    public function testReadsWhatComposerInstalled(): void
    {
        $installation = new Installation();

        self::assertSame(InstalledVersions::getPrettyVersion('sightpress/core'), $installation->version());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $installation->fingerprint());
        self::assertSame($installation->fingerprint(), new Installation()->fingerprint(), 'the same packages, the same fingerprint');
        self::assertSame([], $installation->platformProblems(), 'the PHP running the tests has what core needs');
    }

    public function testSaysWhatThisPhpLacks(): void
    {
        $installation = new Installation('0.8.0', 'abc', ['php' => '>=8.5', 'ext-intl' => '*', 'ext-gd' => '*', 'league/commonmark' => '^2'], '8.4.10', static fn (string $extension): bool => $extension === 'gd');

        self::assertSame('0.8.0', $installation->version());
        self::assertSame('abc', $installation->fingerprint());
        self::assertSame([
            'SightPress 0.8.0 needs PHP >=8.5, and this is PHP 8.4.10.',
            'SightPress 0.8.0 needs PHP\'s intl extension, which is not installed.',
        ], $installation->platformProblems());
    }
}
