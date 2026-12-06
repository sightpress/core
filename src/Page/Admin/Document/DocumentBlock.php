<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

/**
 * One block as a document editor writes it out or reads it back (ADR-0095): its type, its ref when it stands for a
 * block of the page (`b4`), its own data, its looks and, for a block that holds blocks (the columns), the blocks in
 * each of its places. The own data leaves those blocks out: a column keeps its other fields and the blocks in it are
 * in {@see $places}. A locked block carries nothing but its type and ref: its data is taken from the saved page.
 */
final readonly class DocumentBlock
{
    /**
     * @param array<string, mixed>               $data   the block's data without the blocks in its places
     * @param array<string, string>              $styles key => value, as written
     * @param array<string, list<DocumentBlock>> $places place ({@see BlockPlaces}) => the blocks in it, in order
     * @param int                                $line   where it starts in the document (1 for the first line)
     */
    public function __construct(
        public string $type,
        public ?string $ref = null,
        public array $data = [],
        public array $styles = [],
        public array $places = [],
        public int $line = 0,
        public bool $locked = false,
    ) {
    }

    /**
     * What decides whether the block is unchanged: its type, its own data and its looks, but not its place in the
     * document or the blocks inside it (they are compared on their own).
     */
    public function signature(): string
    {
        $styles = $this->styles;
        ksort($styles);

        return (string) json_encode([$this->type, $this->data, $styles], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
    }
}
