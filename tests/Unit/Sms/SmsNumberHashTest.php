<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Sms;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Media\MediaLimits;
use SightPress\Core\Sms\SmsNumberHash;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Module\Sms\PhoneNumber;

#[CoversClass(SmsNumberHash::class)]
#[UsesClass(MediaLimits::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure')]
final class SmsNumberHashTest extends TestCase
{
    public function testTheHashIsKeyedWithTheSecretAndTheSite(): void
    {
        $number = new PhoneNumber('+447400123456');
        $hash = new SmsNumberHash(TenantConfig::fromArray([], '/tmp/project', ['APP_SECRET' => SiteFixture::SECRET]), SiteFixture::site())->of($number);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        self::assertNotSame($hash, new SmsNumberHash(TenantConfig::fromArray([], '/tmp/project', ['APP_SECRET' => SiteFixture::SECRET . 'x']), SiteFixture::site())->of($number));
        self::assertStringNotContainsString('7400123456', $hash);
    }

    public function testWithoutAppSecretNoNumberIsHashed(): void
    {
        $hashes = new SmsNumberHash(TenantConfig::fromArray([], '/tmp/project'), SiteFixture::site());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('APP_SECRET');
        $hashes->of(new PhoneNumber('+447400123456'));
    }
}
