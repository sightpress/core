<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Module\Cache\PageCachePurger;

/**
 * Remembers what was purged.
 */
final class RecordingPurger implements PageCachePurger
{
    /** @var list<string> */
    public array $tags = [];

    public int $sites = 0;

    public function purgeTags(string ...$tags): void
    {
        array_push($this->tags, ...$tags);
    }

    public function purgeSite(): void
    {
        ++$this->sites;
    }
}
