<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Sms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Infrastructure\Sms\TextConsent;
use SightPress\Core\Template\Message;

#[CoversClass(TextConsent::class)]
#[UsesNamespace('SightPress\Core')]
final class TextConsentTest extends TestCase
{
    /** The words of each version people agreed to: when they change, add a version instead of changing one. */
    private const array WORDS = [
        '2026-11-30' => [
            'Send me text messages',
            'Only the ones you choose below. Each one costs this site money, so we keep them short. You can stop them here at any time, or by replying STOP.',
            'Which text messages',
            'When a page is sent to you for review',
        ],
    ];

    public function testTheVersionKeptWithAConsentIsTheVersionOfTheWordsShown(): void
    {
        $words = [];
        foreach (TextConsent::fields() as $field) {
            self::assertFalse($field->required, 'never needed to go on');
            array_push($words, ...self::words($field));
        }

        self::assertSame([TextConsent::VERSION => $words], array_slice(self::WORDS, -1, preserve_keys: true));
    }

    /**
     * @return list<string>
     */
    private static function words(Field $field): array
    {
        $texts = [$field->label, ...($field->hint === null ? [] : [$field->hint])];
        foreach ($field->choices as $choice) {
            self::assertIsNotArray($choice);
            $texts[] = $choice;
        }

        return array_map(static fn (string|Message $text): string => Message::of($text)->text, $texts);
    }
}
