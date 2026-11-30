<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Privacy;

use LogicException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Privacy\PrivacyExtensions;
use SightPress\Core\Infrastructure\Privacy\SiteConsent;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\RecordingLogger;

#[CoversClass(SiteConsent::class)]
#[UsesNamespace('SightPress\Core')]
final class SiteConsentTest extends TestCase
{
    public function testEveryAnswerIsNoAndConsentIsNeverLostSilently(): void
    {
        $consent = new SiteConsent(new PrivacyExtensions(new ArrayContainer(), ModuleRegistry::register([]), new RecordingLogger()));

        self::assertSame([], $consent->purposes());
        self::assertFalse($consent->allows(new ServerRequest('GET', '/'), 'acme_maps.embeds'));
        self::assertFalse($consent->hasConsented(1, 'acme_maps.embeds'));
        $consent->withdraw(1, 'acme_maps.embeds');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The consent for "acme_maps.embeds" can\'t be kept: this version of SightPress stores no consent.');
        $consent->record(1, 'acme_maps.embeds', '2026-11-30');
    }
}
