<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * The question asked before a document is saved that removes blocks or, written without block notation, replaces
 * them all: the blocks that go, and a token that is only good for this text against these blocks, so a changed text
 * is asked about again.
 */
final readonly class DocumentConfirmation
{
    /** `id` of the question, which gets focus. */
    public const string ID = 'document-confirm';

    /**
     * @param list<Message> $removed
     */
    public function __construct(
        public array $removed,
        public bool $replaced,
        public string $token,
    ) {
    }

    /**
     * The token for a text saved against the blocks with the fingerprint.
     */
    public static function token(string $basis, string $text): string
    {
        return hash('sha256', $basis . "\n" . DocumentText::normalise($text));
    }
}
