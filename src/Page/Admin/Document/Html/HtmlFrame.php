<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Html;

use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\FieldLine;

/**
 * A block {@see HtmlCodec} is reading: its marker, its fields, the HTML in it and the blocks in each of its places; or
 * the document itself, with its blocks and the HTML between them.
 *
 * @internal
 */
final class HtmlFrame
{
    public string $body = '';

    /** The line the block's HTML starts on. */
    public int $bodyLine = 0;

    /** @var list<FieldLine> */
    public array $fields = [];

    /** @var array<string, list<DocumentBlock>> */
    public array $places = [];

    /** @var list<DocumentBlock|array{string, int}> blocks, and HTML with the line it starts on */
    public array $items = [];

    /** The place the next blocks go in, `''` outside any `<sp-place>`. */
    public string $place = '';

    /**
     * @param array<string, string> $styles
     */
    public function __construct(
        public readonly ?string $type,
        public readonly ?string $ref,
        public readonly array $styles,
        public readonly int $line,
    ) {
    }

    /**
     * HTML that comes before the next tag.
     */
    public function add(string $html, int $line): void
    {
        if ($this->type === null) {
            if ($html !== '') {
                $this->items[] = [$html, $line];
            }

            return;
        }
        if ($this->place !== '') {
            if (trim($html) !== '') {
                $this->body .= $html;
                $this->bodyLine = $this->bodyLine === 0 ? $line : $this->bodyLine;
            }

            return;
        }
        if ($this->bodyLine === 0 && trim($html) !== '') {
            $this->bodyLine = $line + substr_count(substr($html, 0, strlen($html) - strlen(ltrim($html))), "\n");
        }
        $this->body .= $html;
    }
}
