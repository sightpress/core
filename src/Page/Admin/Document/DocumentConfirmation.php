<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * The question asked before a document is saved that removes blocks or, written without block notation, replaces
 * them all, or that has things in it that saving takes out (a script, a picture in text), or that loses formatting
 * (text only): what goes, and a token that is only good for this text against these blocks, so a changed text
 * is asked about again.
 */
final readonly class DocumentConfirmation
{
    /** `id` of the question, which gets focus. */
    public const string ID = 'document-confirm';

    /**
     * @param list<Message> $removed the blocks that go
     * @param list<Message> $cleaned what reading or cleaning takes out of what was written
     * @param list<Message> $lost    each changed or replaced block with the formats it loses (text only)
     * @param list<Message> $lang    the blocks that lose the language of a phrase (WCAG 3.1.2)
     */
    public function __construct(
        public array $removed,
        public bool $replaced,
        public string $token,
        public array $cleaned = [],
        public array $lost = [],
        public array $lang = [],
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
