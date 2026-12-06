<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * The page as a document in the page editor: the editor, the text in its text area, the fingerprint of the blocks it
 * was opened from, what is wrong with it, what reading it took out, the question asked before saving when blocks
 * would be removed or replaced, and the preview. `refused` shows the text only to be copied: the editor was turned off
 * while it was being written.
 */
final readonly class DocumentView
{
    /** `id` of the text area. */
    public const string ID = 'page-document';

    /** Form field of the text. */
    public const string FIELD = 'document';

    /** Form field of the fingerprint of the blocks the document was opened from. */
    public const string BASIS = 'basis';

    /** Form field that says the person confirmed what saving removes. */
    public const string CONFIRM = 'confirm';

    /** Form field of the language the document's words are in (the text-only editor's labels). */
    public const string LABELS = 'labels';

    /**
     * @param list<DocumentProblem> $problems
     * @param list<Message>         $removed  what reading the document took out
     */
    public function __construct(
        public DocumentEditor $editor,
        public string $text,
        public string $basis,
        public array $problems = [],
        public array $removed = [],
        public ?DocumentConfirmation $confirm = null,
        public ?string $preview = null,
        public bool $refused = false,
        public ?string $labels = null,
    ) {
    }
}
