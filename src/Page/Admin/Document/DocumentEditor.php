<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

/**
 * One of the optional editors that write a page as one document (page-editors.md, ADR-0095): its name in the address
 * (`/admin/pages/{id}/as/markdown`), what the *Edit as* group calls it, the setting that turns it on and off, its codec,
 * the hint under its text area and, for an editor that loses something, the notice above it.
 */
final readonly class DocumentEditor
{
    public function __construct(
        public string $name,
        public string $label,
        public string $setting,
        public DocumentCodec $codec,
        public string $hint,
        public ?string $notice = null,
    ) {
    }
}
