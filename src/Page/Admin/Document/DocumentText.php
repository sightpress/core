<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

/**
 * The text of a document as it is compared and read: line breaks as `\n` (browsers send `\r\n`), no spaces at the
 * ends of lines and no empty lines at the start or end.
 */
final class DocumentText
{
    public static function normalise(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim((string) preg_replace('/[ \t]+$/m', '', $text), "\n");
    }
}
