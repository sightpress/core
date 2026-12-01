<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

/**
 * The folders interface text catalogues are read from: core's, then each module's.
 */
final readonly class CatalogueFolders
{
    /**
     * @param list<string> $folders
     */
    public function __construct(public array $folders)
    {
    }
}
