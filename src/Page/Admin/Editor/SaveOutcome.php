<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use SightPress\Core\Template\Message;
use SightPress\Core\Http\Form\Form;

/**
 * What saving the page editor's form gave: the message that says it was saved, or the form with its errors and the
 * errors of the blocks by pointer (`/blocks/2/data/alt`).
 */
final readonly class SaveOutcome
{
    /**
     * @param array<string, string|Message> $blockErrors pointer => message
     */
    public function __construct(
        public Form $form,
        public array $blockErrors = [],
        public ?Message $saved = null,
    ) {
    }
}
