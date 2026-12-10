<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Logging\PersonalData;
use SightPress\Core\Page\Workflow\WorkflowException;
use SightPress\Core\Sms\Contract\SmsRefused;
use SightPress\Core\Template\Message;
use SightPress\Core\User\UserException;

/**
 * An exception people read keeps what they typed for the screen, and gives logs a message without it (H-1.8).
 */
#[CoversClass(UserException::class)]
#[CoversClass(WorkflowException::class)]
#[CoversClass(SmsRefused::class)]
#[UsesClass(PersonalData::class)]
#[UsesClass(Message::class)]
final class TranslatableTextTest extends TestCase
{
    public function testTheScreenGetsTheValuesAndTheLogDoesNot(): void
    {
        $text = new Message('Another account already uses {email}.', ['email' => 'canary@example.org']);

        foreach ([new UserException($text), new WorkflowException($text), new SmsRefused($text)] as $exception) {
            self::assertSame('Another account already uses [email].', $exception->getMessage());
            self::assertSame('Another account already uses canary@example.org.', (string) $exception->text());
        }
    }
}
