<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Sms;

use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;

/**
 * The consent to text notifications (N-3, GD-7): its purpose, the fields people are asked with and the version of
 * their words, stored with every consent.
 */
final class TextConsent
{
    public const string PURPOSE = 'sms.notifications';

    /** When the words of {@see fields()} last changed. A test fails when they change without it. */
    public const string VERSION = '2026-11-30';

    /** Consents given before they were kept with the version of the text. */
    public const string BEFORE = 'before 0.6.0';

    /** Someone who had agreed on the site and replied STOP, then replied START. */
    public const string START = 'START reply';

    /**
     * "Send me text messages", and which ones. Never ticked for the person.
     *
     * @return list<Field>
     */
    public static function fields(): array
    {
        return [
            new Field('texts', 'Send me text messages', FieldType::Checkbox, hint: 'Only the ones you choose below. Each one costs this site money, so we keep them short. You can stop them here at any time, or by replying STOP.', required: false),
            new Field('notifications', 'Which text messages', FieldType::Checkboxes, required: false, choices: TextMessages::notifications()),
        ];
    }
}
