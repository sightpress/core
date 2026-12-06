<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * Something in a document that keeps it from being saved, with the line it is on and the block it is in, so the
 * error list can say "Line 12, block 4 (Picture): …".
 */
final readonly class DocumentProblem
{
    /**
     * @param int          $line  1 for the first line, 0 when it is about the whole document
     * @param Message|null $block the block it is in ("block 4 (Picture)"), null outside any block
     */
    public function __construct(
        public int $line,
        public Message $message,
        public ?Message $block = null,
    ) {
    }

    /**
     * The problem as one sentence for the error list.
     */
    public function text(): Message
    {
        return match (true) {
            $this->line > 0 && $this->block !== null => new Message('Line {line}, {block}: {problem}', ['line' => $this->line, 'block' => $this->block, 'problem' => $this->message]),
            $this->line > 0 => new Message('Line {line}: {problem}', ['line' => $this->line, 'problem' => $this->message]),
            default => $this->message,
        };
    }
}
