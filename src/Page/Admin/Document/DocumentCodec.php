<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

/**
 * One notation of a page as a document (HTML, Markdown or text only; ADR-0095). A codec only knows its notation: it
 * writes a {@see BlockDocument} out and reads a document into {@see DocumentBlock}s, and {@see DocumentAssembler}
 * turns those back into the page's blocks under the same rules for every codec.
 *
 * Writing and reading again must give the same blocks: `read(write($document))` has, for every block, the same
 * signature as reading that block alone, which is what lets an unchanged block keep its stored data exactly.
 */
interface DocumentCodec
{
    public function write(BlockDocument $document): string;

    /**
     * Never throws on what a person typed: what is wrong is in {@see ReadDocument::$problems}.
     */
    public function read(string $text, BlockDocument $document): ReadDocument;
}
