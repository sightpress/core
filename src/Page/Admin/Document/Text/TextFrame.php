<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Text;

use SightPress\Core\Page\Admin\Document\DocumentBlock;

/**
 * A block {@see TextCodec} is reading: its marker, its lines and the blocks in each of its places; or the document
 * itself, with its blocks and the lines between them.
 *
 * @internal
 */
final class TextFrame
{
    /** @var list<array{string, int}> */
    public array $lines = [];

    /** @var array<string, list<DocumentBlock>> */
    public array $places = [];

    /** @var list<DocumentBlock|array{string, int}> */
    public array $items = [];

    /** The place the next blocks go in (`columns.2`), `''` before the first. */
    public string $place = '';

    public function __construct(
        public readonly ?string $type,
        public readonly ?string $ref,
        public readonly int $line,
        public readonly ?self $parent,
    ) {
    }
}
