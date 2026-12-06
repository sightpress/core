<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Block\Contract\BlockStyleChoices;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Revision\RevisionDiff;
use SightPress\Core\Template\Message;

/**
 * Turns what a codec read back into the page's blocks, under the same rules for every codec (page-editors.md, *How
 * the round trip works*; ADR-0095):
 *
 * 1. a block with a ref whose own data and looks read the same as when it was written out is the saved block,
 *    exactly, wherever it now is (so open and save changes nothing, and moving a block keeps it);
 * 2. a changed block with a ref is the same block with the new data and the looks written in its marker;
 * 3. a block without a ref is a new block (codecs make them from content outside any marker);
 * 4. a ref missing from the document is a removed block, one somewhere else a moved one;
 * 5. a ref used twice, a ref that isn't on the page, a type that isn't installed, a field or place the type doesn't
 *    have, or a locked block with fields saves nothing.
 *
 * Locked blocks always take their data from the saved page. What the block checks say about the result is left to
 * the save.
 */
final readonly class DocumentAssembler
{
    public function __construct(private BlockTypeCatalogue $types)
    {
    }

    public function assemble(ReadDocument $read, BlockDocument $opened, DocumentCodec $codec): Assembly
    {
        $problems = $read->problems;
        if ($problems === []) {
            $used = [];
            $count = 0;
            $problems = $this->check($read->blocks, $opened, $used, $count, 1);
            if ($count > BlockDocument::MAX_BLOCKS) {
                $problems[] = new DocumentProblem(0, new Message('The document has {count} blocks, more than the {max} a page can have. Split it into more pages.', ['count' => $count, 'max' => BlockDocument::MAX_BLOCKS]));
            }
        }
        if ($problems !== []) {
            return new Assembly(problems: $problems);
        }
        $expected = [];
        self::signatures($codec->read($codec->write($opened), $opened)->blocks, $this->types, $expected);
        $result = new AssemblyState();
        $blocks = $this->build($read->blocks, '/blocks', '', $opened, $expected, $result);
        $removed = [];
        foreach ($opened->refs() as $ref) {
            if (!isset($result->locations[$ref])) {
                $removed[] = $this->removed($ref, $opened);
            }
        }

        return new Assembly(
            $blocks,
            removed: $removed,
            moved: self::moved($opened, $result->locations),
            replaced: !$read->marked && $opened->refs() !== [],
            places: $result->places,
            changed: $result->changed,
        );
    }

    /**
     * @param list<DocumentBlock> $blocks
     * @param array<string, true> $used
     *
     * @return list<DocumentProblem>
     */
    private function check(array $blocks, BlockDocument $opened, array &$used, int &$count, int $depth): array
    {
        $problems = [];
        foreach ($blocks as $block) {
            ++$count;
            $type = $this->types->get($block->type);
            $name = BlockDocument::named($block->ref, $type?->label() ?? $block->type);
            if ($depth > BlockDocument::MAX_DEPTH) {
                $problems[] = new DocumentProblem($block->line, new Message('Blocks can be at most {max} deep inside other blocks.', ['max' => BlockDocument::MAX_DEPTH]), $name);
                continue;
            }
            if ($block->ref !== null) {
                $original = $opened->original($block->ref);
                if ($original === null) {
                    $problems[] = new DocumentProblem($block->line, new Message('There is no block {ref} on this page. To add a new block, leave its number out.', ['ref' => substr($block->ref, 1)]), $name);
                    continue;
                }
                $name = $opened->name($block->ref);
                if (isset($used[$block->ref])) {
                    $problems[] = new DocumentProblem($block->line, new Message('Block {ref} is in the document twice. To copy a block, leave the number out of the copy.', ['ref' => substr($block->ref, 1)]), $name);
                    continue;
                }
                $used[$block->ref] = true;
                if (($original['type'] ?? null) !== $block->type) {
                    $problems[] = new DocumentProblem($block->line, new Message('Block {ref} is a {label} block: its type can’t be changed here. Remove it and add a new block instead.', ['ref' => substr($block->ref, 1), 'label' => Message::of($type?->label() ?? $block->type)]), $name);
                    continue;
                }
                if ($opened->isLocked($block->ref)) {
                    if ($block->data !== [] || $block->styles !== [] || $block->places !== []) {
                        $problems[] = new DocumentProblem($block->line, new Message('This block can only be changed in the block view. Here it can be moved or removed, so leave its marker empty.'), $name);
                    }
                    continue;
                }
            } elseif ($type === null) {
                $problems[] = new DocumentProblem($block->line, new Message('There is no type of block called “{type}” on this site.', ['type' => $block->type]), $name);
                continue;
            } elseif (!BlockPlaces::writable($type->schema())) {
                $problems[] = new DocumentProblem($block->line, new Message('A {label} block can only be added in the block view.', ['label' => Message::of($type->label())]), $name);
                continue;
            }
            $problems = [...$problems, ...$this->checkStyles($block, $name)];
            foreach ($block->places as $key => $children) {
                if (BlockPlaces::parse($type?->schema() ?? [], $key) === null) {
                    $problems[] = new DocumentProblem($block->line, new Message('This block has no place for blocks called “{place}”.', ['place' => $key]), $name);
                    continue;
                }
                $problems = [...$problems, ...$this->check($children, $opened, $used, $count, $depth + 1)];
            }
        }

        return $problems;
    }

    /**
     * @return list<DocumentProblem>
     */
    private function checkStyles(DocumentBlock $block, Message $name): array
    {
        $styles = $this->types->stylesOf($block->type);
        $choices = $styles === null ? [] : BlockStyleChoices::choices($styles);
        $problems = [];
        foreach ($block->styles as $key => $value) {
            if (!in_array($value, $choices[$key] ?? [], true)) {
                $problems[] = new DocumentProblem($block->line, new Message('“{key}={value}” isn’t a look this block can have.', ['key' => $key, 'value' => $value]), $name);
            }
        }

        return $problems;
    }

    /**
     * @param list<DocumentBlock>             $blocks
     * @param array<string, string>           $expected ref => signature of the block as written out
     *
     * @return list<array{type: string, version: int, data: array<array-key, mixed>, styles?: array<string, string>}>
     */
    private function build(array $blocks, string $pointer, string $list, BlockDocument $opened, array $expected, AssemblyState $result): array
    {
        $built = [];
        foreach ($blocks as $index => $block) {
            $at = $pointer . '/' . $index;
            $type = $this->types->get($block->type);
            $schema = $type?->schema() ?? [];
            $result->places[$at] = [$block->line, $block->ref === null ? BlockDocument::named(null, $type?->label() ?? $block->type) : $opened->name($block->ref)];
            if ($block->ref !== null) {
                $result->locations[$block->ref] = [$list, $index];
            }
            $original = $block->ref === null ? null : $opened->original($block->ref);
            if ($original !== null && $block->ref !== null && $opened->isLocked($block->ref)) {
                /** @var array{type: string, version: int, data: array<array-key, mixed>, styles?: array<string, string>} $original */
                $built[] = $original;
                continue;
            }
            $styles = BlockStyleChoices::clean($this->types->stylesOf($block->type), $block->styles);
            $places = [];
            foreach ($block->places as $key => $children) {
                [$field, $item, $inItem] = BlockPlaces::parse($schema, $key) ?? [$key, null, null];
                $places[$key] = $this->build($children, $at . '/data/' . $field . ($item === null ? '' : '/' . ($item - 1) . '/' . $inItem), ($block->ref ?? $at) . ':' . $key, $opened, $expected, $result);
            }
            if ($original === null || $block->ref === null) {
                $built[] = ['type' => $block->type, 'version' => $type?->version() ?? 1, 'data' => BlockPlaces::join($schema, $block->data, $places)] + ($styles === [] ? [] : ['styles' => $styles]);
                continue;
            }
            /** @var array<array-key, mixed> $savedData */
            $savedData = is_array($original['data'] ?? null) ? $original['data'] : [];
            $savedStyles = is_array($original['styles'] ?? null) ? $original['styles'] : [];
            $version = is_int($original['version'] ?? null) ? $original['version'] : ($type?->version() ?? 1);
            $same = ($expected[$block->ref] ?? null) === new DocumentBlock($block->type, data: $block->data, styles: $styles)->signature();
            if (!$same) {
                $result->changed[] = $block->ref;
            }
            $data = BlockPlaces::join($schema, $same ? BlockPlaces::split($schema, $savedData)[0] : $block->data, $places);
            if ($same && $data === $savedData) {
                /** @var array{type: string, version: int, data: array<array-key, mixed>, styles?: array<string, string>} $original */
                $built[] = $original;
                continue;
            }
            /** @var array<string, string> $savedStyles */
            $kept = $same ? $savedStyles : $styles;
            $built[] = ['type' => $block->type, 'version' => $version, 'data' => $data] + ($kept === [] ? [] : ['styles' => $kept]);
        }

        return $built;
    }

    /**
     * The signature of each block with a ref, as a codec read it back.
     *
     * @param list<DocumentBlock>   $blocks
     * @param array<string, string> $signatures
     */
    private static function signatures(array $blocks, BlockTypeCatalogue $types, array &$signatures): void
    {
        foreach ($blocks as $block) {
            if ($block->ref !== null) {
                $styles = BlockStyleChoices::clean($types->stylesOf($block->type), $block->styles);
                $signatures[$block->ref] = new DocumentBlock($block->type, data: $block->data, styles: $styles)->signature();
            }
            foreach ($block->places as $children) {
                self::signatures($children, $types, $signatures);
            }
        }
    }

    /**
     * How many blocks are somewhere else: in another list, or out of order with the others that stayed in theirs.
     *
     * @param array<string, array{string, int}> $after ref => where it is now
     */
    private static function moved(BlockDocument $opened, array $after): int
    {
        $moved = 0;
        $lists = [];
        foreach ($after as $ref => [$list, $index]) {
            if (($opened->location($ref)[0] ?? null) !== $list) {
                ++$moved;
                continue;
            }
            $lists[$list][$index] = $ref;
        }
        foreach ($lists as $refs) {
            ksort($refs);
            $was = array_values(array_filter($opened->refs(), static fn (string $ref): bool => in_array($ref, $refs, true)));
            $common = array_filter(RevisionDiff::common($was, array_values($refs)), static fn (array $pair): bool => $pair[0] !== null && $pair[1] !== null);
            $moved += count($refs) - count($common);
        }

        return $moved;
    }

    /**
     * The removed block as the confirmation lists it: its name and its first words.
     */
    private function removed(string $ref, BlockDocument $opened): Message
    {
        $words = self::words($opened->original($ref)['data'] ?? []);

        return $words === ''
            ? $opened->name($ref)
            : new Message('{block}: “{words}”', ['block' => $opened->name($ref), 'words' => $words]);
    }

    /**
     * The first words of a block's text, for telling blocks apart.
     */
    private static function words(mixed $data): string
    {
        if (is_string($data)) {
            $text = RevisionDiff::plain($data);

            return mb_strlen($text) > 60 ? rtrim(mb_substr($text, 0, 59)) . '…' : $text;
        }
        foreach (is_array($data) ? $data : [] as $key => $value) {
            if ($key === 'type' || $key === 'version' || (is_string($value) && preg_match('/^[a-z_]+$/', $value) === 1)) {
                continue;
            }
            $words = self::words($value);
            if ($words !== '') {
                return $words;
            }
        }

        return '';
    }
}
