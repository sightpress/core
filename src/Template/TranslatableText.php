<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use SightPress\Core\Infrastructure\Logging\PersonalData;
use Throwable;

/**
 * For exceptions whose message people read: built with a {@see Message} (or a plain en-GB text), they keep it for
 * {@see text()}, so a screen can show it in the viewer's language; `getMessage()` is the en-GB sentence, for logs,
 * with personal data masked ({@see PersonalData::message()}): the person sees what they typed, a log never does.
 */
trait TranslatableText
{
    private Message $text;

    public function __construct(string|Message $message = '', int $code = 0, ?Throwable $previous = null)
    {
        $this->text = Message::of($message);
        parent::__construct(PersonalData::message($this->text), $code, $previous);
    }

    /**
     * The message, to be shown translated.
     */
    public function text(): Message
    {
        return $this->text;
    }
}
