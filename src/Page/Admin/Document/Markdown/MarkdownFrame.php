<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Markdown;

use SightPress\Core\Page\Admin\Document\DocumentBlock;

/**
 * A block {@see MarkdownCodec} is reading: its marker, the lines of its body, the place it is filling and the blocks
 * in each place; or the document itself, with its blocks and the lines between them.
 *
 * @internal
 */
final class MarkdownFrame
{
    /** @var list<array{string, int}> */
    public array $body = [];

    /** @var array<string, list<DocumentBlock>> */
    public array $places = [];

    /** @var list<DocumentBlock|array{string, int}> */
    public array $items = [];

    /** The place the next blocks go in (`columns.2`), `''` before the first. */
    public string $place = '';

    /**
     * @param array<string, string> $styles
     */
    public function __construct(
        public readonly ?string $type,
        public readonly int $fence,
        public readonly int $line,
        public readonly ?string $ref,
        public readonly array $styles,
    ) {
    }
}
