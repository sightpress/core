<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

/**
 * One field of a block as a document writes it: its name (`alt`, `images.2.alt`) and its value as text, with the line
 * it was read from.
 */
final readonly class FieldLine
{
    public function __construct(
        public string $name,
        public string $value,
        public int $line = 0,
    ) {
    }
}
