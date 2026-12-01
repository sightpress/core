<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Catalogue;

/**
 * What {@see CatalogueChecker} found in a folder.
 */
final readonly class CatalogueCheck
{
    /**
     * @param list<CatalogueStatus> $files
     * @param list<string>          $problems
     */
    public function __construct(
        public array $files,
        public array $problems,
    ) {
    }
}
