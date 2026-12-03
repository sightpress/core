<?php

declare(strict_types=1);

namespace SightPress\Core\Block;

use SightPress\Core\Template\Message;
use SightPress\Module\Block\BlockType;

/**
 * A core block type whose data has rules its schema can't say, such as a table's rows each having one cell per
 * column ({@see Contract\TableShape}). The block validator asks after the schema passed; any problem keeps the block
 * from being saved.
 */
interface ShapedBlockType extends BlockType
{
    /**
     * @param array<string, mixed> $data data that passed the schema
     *
     * @return array<string, Message> JSON Pointer in the data => what is wrong there
     */
    public function shapeProblems(array $data): array;
}
