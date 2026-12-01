<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Catalogue;

/**
 * How far the review of one catalogue file is.
 */
final readonly class CatalogueStatus
{
    /**
     * @param int  $final   the texts a fluent speaker has reviewed
     * @param bool $offered whether people can choose it
     */
    public function __construct(
        public string $name,
        public int $texts,
        public int $final,
        public bool $offered,
    ) {
    }

    /**
     * Whole percents, rounded down, so 100 means all of them.
     */
    public function percent(): int
    {
        return $this->texts === 0 ? 100 : intdiv($this->final * 100, $this->texts);
    }
}
