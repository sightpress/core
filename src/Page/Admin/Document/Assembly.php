<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * A document turned back into the page's blocks ({@see DocumentAssembler}), or the problems that keep it from being
 * saved. Says what saving it would do that needs a confirmation (blocks removed, or every block replaced by a document
 * without block notation) and how many blocks it moves; and, for the block checks' errors, which line each block
 * started on.
 */
final readonly class Assembly
{
    /**
     * @param list<array{type: string, version: int, data: array<array-key, mixed>, styles?: array<string, string>}> $blocks
     * @param list<DocumentProblem> $problems
     * @param list<Message>         $removed  the blocks that saving removes, in reading order
     * @param bool                  $replaced the document has no block notation, so it replaces every block
     * @param array<string, array{int, Message}> $places pointer of each block (`/blocks/2/data/columns/0/blocks/1`) => its line and name
     * @param list<string>          $changed  refs of the blocks whose own data or looks changed
     */
    public function __construct(
        public array $blocks = [],
        public array $problems = [],
        public array $removed = [],
        public int $moved = 0,
        public bool $replaced = false,
        public array $places = [],
        public array $changed = [],
    ) {
    }

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    /**
     * Whether saving needs the person to confirm first: blocks would be removed, or the page replaced.
     */
    public function needsConfirmation(): bool
    {
        return $this->replaced || $this->removed !== [];
    }

    /**
     * A problem the block checks found at a pointer (`/blocks/2/data/alt`), placed on the line of the block it is in.
     */
    public function problemAt(string $pointer, Message $message): DocumentProblem
    {
        $best = null;
        foreach (array_keys($this->places) as $place) {
            if (($pointer === $place || str_starts_with($pointer, $place . '/')) && strlen($place) > strlen($best ?? '')) {
                $best = $place;
            }
        }
        if ($best === null) {
            return new DocumentProblem(0, $message);
        }
        [$line, $name] = $this->places[$best];

        return new DocumentProblem($line, $message, $name);
    }
}
