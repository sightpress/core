<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Template\Message;

/**
 * A codec that can't write every format (the text-only editor): what saving a document would lose, so the person is
 * asked first (page-editors.md, *Text only is a convenience editor*).
 */
interface LossyCodec extends DocumentCodec
{
    /**
     * @return array{list<Message>, list<Message>} each changed or replaced block with the formats it loses, and the
     *                                             blocks that lose the language of a phrase (`lang`, WCAG 3.1.2)
     */
    public function losses(BlockDocument $opened, Assembly $assembly): array;
}
