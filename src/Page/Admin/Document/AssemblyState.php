<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * What {@see DocumentAssembler} notes while it builds the blocks: where each ref ended up, which blocks changed and
 * where each block started.
 *
 * @internal
 */
final class AssemblyState
{
    /** @var array<string, array{string, int}> ref => [list it is in, place in that list] */
    public array $locations = [];

    /** @var list<string> */
    public array $changed = [];

    /** @var array<string, array{int, Message}> */
    public array $places = [];
}
