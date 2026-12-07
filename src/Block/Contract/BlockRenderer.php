<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

use SightPress\Module\Block\BlockContext;

/**
 * Turns stored blocks into HTML, Markdown and schema.org nodes. Blocks of types that are no longer installed are
 * left out.
 */
interface BlockRenderer
{
    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    public function html(array $blocks, BlockContext $context): string;

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    public function markdown(array $blocks, BlockContext $context): string;

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     *
     * @return list<array<string, mixed>>
     */
    public function structuredData(array $blocks, BlockContext $context): array;

    /**
     * Looks up, in one go, what the blocks need from the media library, for a context that will render them a few at a
     * time (the page editor's previews), so they don't each ask for their own (H-2.4).
     *
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    public function preload(array $blocks, BlockContext $context): void;
}
