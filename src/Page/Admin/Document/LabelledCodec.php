<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

/**
 * A codec whose notation uses words in the person's admin language (the text-only editor's labels). The form carries
 * the language a document was written in, so it is read back with the same words.
 */
interface LabelledCodec extends DocumentCodec
{
    public function inLanguage(string $locale): DocumentCodec;
}
