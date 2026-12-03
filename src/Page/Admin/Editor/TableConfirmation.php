<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use SightPress\Core\Template\Message;

/**
 * The question the page editor asks before a table's row or column with text in it is removed, shown in the grid
 * it is about, with a button that removes it and one that keeps it.
 */
final readonly class TableConfirmation
{
    /**
     * @param string $table   pointer of the grid the question is shown in (`/blocks/0/data/rows`)
     * @param string $id      `id` of the question, which gets focus
     * @param string $remove  the `op` that removes it
     * @param string $keep    the `op` that keeps it
     */
    public function __construct(
        public string $table,
        public string $id,
        public Message $question,
        public string $remove,
        public Message $removeLabel,
        public string $keep,
        public Message $keepLabel,
    ) {
    }
}
