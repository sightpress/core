<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Template\Message;

/**
 * A page's blocks in one language, ready to be written out as one document (ADR-0095). Every block gets a ref (`b1`,
 * `b2` …, in reading order, nested blocks too): blocks have no id of their own, so the refs only mean something
 * against these blocks, which {@see $basis} fingerprints. A block whose type isn't installed, or whose data can't be
 * written as fields, is locked: it is written as a marker only, and its data always comes from here.
 */
final readonly class BlockDocument
{
    /** The most characters a document may have. */
    public const int MAX_LENGTH = 1_000_000;

    /** The most blocks a document may have, nested ones included. */
    public const int MAX_BLOCKS = 1_000;

    /** How deep blocks may be inside blocks (a block in a column is at depth 2). */
    public const int MAX_DEPTH = 4;

    /**
     * @param list<DocumentBlock>                                                                                 $blocks
     * @param array<string, array{block: array<array-key, mixed>, locked: bool, label: string, at: array{string, int}}> $refs ref => the block as saved
     */
    private function __construct(
        public array $blocks,
        private array $refs,
        public string $basis,
    ) {
    }

    /**
     * @param list<array<array-key, mixed>> $blocks the blocks as saved
     */
    public static function open(array $blocks, BlockTypeCatalogue $types): self
    {
        $refs = [];
        $document = self::documentBlocks($blocks, $types, $refs, '');

        return new self($document, $refs, self::basis($blocks));
    }

    /**
     * The same document with other blocks in it, against the same saved blocks (a document as a person changed it).
     *
     * @param list<DocumentBlock> $blocks
     */
    public function withBlocks(array $blocks): self
    {
        return new self($blocks, $this->refs, $this->basis);
    }

    /**
     * A fingerprint of the saved blocks the document was opened from, carried by the form: a save against blocks
     * that changed since is refused, because its refs would point to other blocks.
     *
     * @param list<mixed> $blocks
     */
    public static function basis(array $blocks): string
    {
        return hash('sha256', (string) json_encode($blocks, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE));
    }

    /**
     * The block a ref stands for, exactly as it was saved.
     *
     * @return array<array-key, mixed>|null
     */
    public function original(string $ref): ?array
    {
        return $this->refs[$ref]['block'] ?? null;
    }

    /**
     * Where the block was: `['', 2]` for the third block of the page, `['b5:columns.2', 0]` for the first block in the
     * second column of block 5.
     *
     * @return array{string, int}|null
     */
    public function location(string $ref): ?array
    {
        return $this->refs[$ref]['at'] ?? null;
    }

    public function isLocked(string $ref): bool
    {
        return $this->refs[$ref]['locked'] ?? false;
    }

    /**
     * Every ref, in reading order.
     *
     * @return list<string>
     */
    public function refs(): array
    {
        return array_keys($this->refs);
    }

    /**
     * What the block is called in messages: "block 4 (Picture)".
     */
    public function name(string $ref): Message
    {
        return self::named($ref, $this->refs[$ref]['label'] ?? $ref);
    }

    /**
     * "block 4 (Picture)", from the ref `b4`; "the new Picture block" without a ref.
     */
    public static function named(?string $ref, string|Message $label): Message
    {
        return $ref === null
            ? new Message('the new {label} block', ['label' => Message::of($label)])
            : new Message('block {number} ({label})', ['number' => substr($ref, 1), 'label' => Message::of($label)]);
    }

    /**
     * @param list<array<array-key, mixed>>                                                                         $blocks
     * @param array<string, array{block: array<array-key, mixed>, locked: bool, label: string, at: array{string, int}}> $refs
     *
     * @return list<DocumentBlock>
     */
    private static function documentBlocks(array $blocks, BlockTypeCatalogue $types, array &$refs, string $list): array
    {
        $document = [];
        foreach ($blocks as $index => $block) {
            $typeName = is_string($block['type'] ?? null) ? $block['type'] : '';
            $type = $types->get($typeName);
            $ref = 'b' . (count($refs) + 1);
            /** @var array<array-key, mixed> $data */
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $schema = $type?->schema() ?? [];
            [$own, $places] = BlockPlaces::split($schema, $data);
            $styles = is_array($block['styles'] ?? null) ? array_filter($block['styles'], 'is_string') : [];
            $locked = $type === null || !BlockPlaces::writable($schema) || !FieldLines::fits($schema, $own)
                || array_any(array_keys($styles), static fn (int|string $key): bool => !is_string($key))
                || array_any($places, static fn (array $list): bool => !array_all($list, static fn (mixed $block): bool => is_array($block)));
            $refs[$ref] = ['block' => $block, 'locked' => $locked, 'label' => $type?->label() ?? $typeName, 'at' => [$list, $index]];
            if ($locked) {
                $document[] = new DocumentBlock($typeName, $ref, locked: true);
                continue;
            }
            $children = [];
            foreach ($places as $key => $inside) {
                /** @var list<array<array-key, mixed>> $inside */
                $children[$key] = self::documentBlocks($inside, $types, $refs, $ref . ':' . $key);
            }
            /** @var array<string, mixed> $own */
            /** @var array<string, string> $styles */
            $document[] = new DocumentBlock($typeName, $ref, $own, $styles, $children);
        }

        return $document;
    }
}
