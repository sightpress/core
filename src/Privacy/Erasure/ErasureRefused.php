<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use RuntimeException;
use SightPress\Core\Template\Message;

/**
 * An account can't be deleted now; the message says why to the person asking.
 */
final class ErasureRefused extends RuntimeException
{
    public function __construct(public readonly Message $text)
    {
        parent::__construct($text->text);
    }

    public static function lastAdmin(): self
    {
        return new self(new Message('This is the only admin account that can sign in, so it can’t be deleted. Make someone else an admin first.'));
    }
}
