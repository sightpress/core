<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Workflow;

use SightPress\Core\Infrastructure\Logging\PersonalData;
use SightPress\Core\Template\Message;
use DomainException;

/**
 * A workflow step that can't be taken: the page isn't in the state the step starts from, or the person may not take
 * it ({@see $forbidden}, answered with 403).
 */
final class WorkflowException extends DomainException
{
    private Message $text;

    public function __construct(string|Message $message, public readonly bool $forbidden = false)
    {
        $this->text = Message::of($message);
        parent::__construct(PersonalData::message($this->text));
    }

    /**
     * The message, to be shown translated.
     */
    public function text(): Message
    {
        return $this->text;
    }
}
