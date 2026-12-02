<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\DateExample;
use SightPress\Core\Template\Format\IntlLocaleFormats;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;

#[CoversClass(DateExample::class)]
#[CoversClass(Message::class)]
#[CoversClass(Translations::class)]
#[UsesClass(IntlLocaleFormats::class)]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Tenant')]
#[\PHPUnit\Framework\Attributes\UsesNamespace('SightPress\Core\Template')]
final class DateExampleTest extends TestCase
{
    public function testTheExampleIsInTheReadersOwnOrder(): void
    {
        self::assertSame(['27/11/2026', '11/27/2026', '27.11.2026', '2026-11-27'], array_map(
            static fn (string $locale): string => new DateExample()->in($locale),
            ['en-GB', 'en-US', 'de-CH', 'fr-CA'],
        ));
        self::assertSame('27.11.2026, 14:30', new DateExample(true)->in('de-DE'));
        self::assertSame('27/11/2026, 14:30', (string) new DateExample(true));
    }

    public function testAMessageCarriesItAndTranslationsWriteItInTheAdminLanguage(): void
    {
        $message = new Message('A day, for example {example}.', ['example' => new DateExample()]);

        self::assertSame('A day, for example 27/11/2026.', (string) $message);
        self::assertEquals($message, Message::import($message->export()));
        self::assertSame('A day, for example 27/11/2026.', Translations::fromDirectories([])->translate($message, [], 'en-US'));
    }
}
