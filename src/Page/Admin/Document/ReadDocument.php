<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * What a codec read from a document: its blocks in order, whether it had any block notation at all, what is wrong
 * with it, and what was taken out while reading it (the report of what cleaning removed).
 */
final readonly class ReadDocument
{
    /**
     * @param list<DocumentBlock>   $blocks
     * @param bool                  $marked   whether any block marker was found (a document without them replaces the page)
     * @param list<DocumentProblem> $problems
     * @param list<Message>         $removed  what reading or cleaning took out, for the person to check
     */
    public function __construct(
        public array $blocks,
        public bool $marked,
        public array $problems = [],
        public array $removed = [],
    ) {
    }
}
