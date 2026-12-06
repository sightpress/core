<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Document;

use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\FieldLine;
use SightPress\Core\Page\Admin\Document\FieldLines;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Template\Message;

/**
 * A codec for tests of the shared document rules (ADR-0095): blocks as a JSON list of `{ref, type, styles, fields,
 * places, locked}`, fields as `name: value` text through {@see FieldLines}. A document that doesn't start with `[` has
 * no notation: each paragraph becomes a paragraph of one text block. A block's line is its place in reading order.
 */
final readonly class JsonDocumentCodec implements DocumentCodec
{
    public function __construct(private BlockTypeCatalogue $types)
    {
    }

    public function write(BlockDocument $document): string
    {
        return (string) json_encode(array_map($this->node(...), $document->blocks), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function read(string $text, BlockDocument $document): ReadDocument
    {
        $text = trim($text);
        if ($text === '') {
            return new ReadDocument([], false);
        }
        if (!str_starts_with($text, '[')) {
            $paragraphs = preg_split('/\n\s*\n/', $text);
            $html = implode('', array_map(static fn (string $paragraph): string => '<p>' . htmlspecialchars(trim($paragraph)) . '</p>', is_array($paragraphs) ? $paragraphs : []));

            return new ReadDocument([new DocumentBlock('rich_text', data: ['html' => $html], line: 1)], false);
        }
        $nodes = json_decode($text, true);
        if (!is_array($nodes)) {
            return new ReadDocument([], true, [new DocumentProblem(1, new Message('A block marker isn’t closed.'))]);
        }
        $line = 0;
        $problems = [];
        $blocks = $this->blocks($nodes, $line, $problems);

        return new ReadDocument($blocks, true, $problems, str_contains($text, '<script') ? [new Message('A script is taken out.')] : []);
    }

    /**
     * @return array<string, mixed>
     */
    private function node(DocumentBlock $block): array
    {
        $schema = $this->types->get($block->type)?->schema() ?? [];
        $fields = [];
        foreach (FieldLines::write($schema, $block->data) as $field) {
            $fields[$field->name] = $field->value;
        }
        $places = [];
        foreach ($block->places as $key => $children) {
            $places[$key] = array_map($this->node(...), $children);
        }

        return ['ref' => $block->ref, 'type' => $block->type, 'styles' => $block->styles, 'fields' => $fields, 'places' => $places, 'locked' => $block->locked];
    }

    /**
     * @param array<array-key, mixed> $nodes
     * @param list<DocumentProblem>   $problems
     *
     * @return list<DocumentBlock>
     */
    private function blocks(array $nodes, int &$line, array &$problems): array
    {
        $blocks = [];
        foreach ($nodes as $node) {
            ++$line;
            if (!is_array($node) || !is_string($node['type'] ?? null)) {
                $problems[] = new DocumentProblem($line, new Message('A block marker can’t be read.'));
                continue;
            }
            $ref = is_string($node['ref'] ?? null) ? $node['ref'] : null;
            $type = $node['type'];
            $name = BlockDocument::named($ref, $this->types->get($type)?->label() ?? $type);
            $lines = [];
            foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $field => $value) {
                $lines[] = new FieldLine((string) $field, is_scalar($value) ? (string) $value : '', $line);
            }
            [$data, $fieldProblems] = $this->types->get($type) === null && $lines === []
                ? [[], []]
                : FieldLines::read($this->types->get($type)?->schema() ?? [], $lines, $name);
            $problems = [...$problems, ...$fieldProblems];
            $start = $line;
            $places = [];
            foreach (is_array($node['places'] ?? null) ? $node['places'] : [] as $key => $children) {
                $places[(string) $key] = $this->blocks(is_array($children) ? $children : [], $line, $problems);
            }
            /** @var array<string, string> $styles */
            $styles = is_array($node['styles'] ?? null) ? array_filter($node['styles'], 'is_string') : [];
            $blocks[] = new DocumentBlock($type, $ref, $data, $styles, $places, $start);
        }

        return $blocks;
    }
}
