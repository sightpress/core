<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

use SightPress\Core\Template\Message;

/**
 * The details editors can put in text as `{{ site.name }}` (placeholders, ADR-0089), for modules that fill in texts
 * outside blocks or offer the details to editors.
 */
interface TextDetails
{
    /**
     * The first placeholder of a plain text that isn't a known detail, as it is written, or null when all are.
     * Personal details count as unknown: texts outside blocks are shown to everyone.
     */
    public function unknownIn(string $text): ?string;

    /**
     * A plain text with its placeholders filled in, for everyone: personal details give their fallback. The result is
     * plain text, to be escaped where it is shown.
     */
    public function fill(string $text, string $locale, PlaceholderPage $page): string;

    /**
     * What the editor's "Insert detail" menu offers, with the value each has now (null for personal ones).
     *
     * @return list<array{name: non-empty-string, label: string, description: string, value: ?string, personal: bool}>
     */
    public function choices(string $locale, PlaceholderPage $page): array;

    /**
     * The placeholders of a block that will show nothing: the value is empty and there is no fallback, or it is
     * personal, without a fallback, and the page is for everyone.
     *
     * @param array{type: string, data: array<string, mixed>, ...} $block
     *
     * @return list<array{pointer: string, message: Message}> the pointers are those of the block's data
     */
    public function gaps(array $block, string $locale, PlaceholderPage $page, bool $public): array;

    /**
     * Whether the blocks hold a personal placeholder, also inside other blocks.
     *
     * @param array<array-key, mixed> $blocks
     */
    public function personalIn(array $blocks): bool;

    /**
     * Whether editors can put details in the text fields of blocks of this type.
     */
    public function offeredIn(string $blockType): bool;
}
