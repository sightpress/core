<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\Admin\Document\Assembly;
use SightPress\Core\Page\Admin\Document\AssemblyState;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\BlockPlaces;
use SightPress\Core\Page\Admin\Document\DocumentAssembler;
use SightPress\Core\Page\Admin\Document\DocumentBlock;
use SightPress\Core\Page\Admin\Document\DocumentCodec;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\DocumentText;
use SightPress\Core\Page\Admin\Document\FieldLine;
use SightPress\Core\Page\Admin\Document\FieldLines;
use SightPress\Core\Page\Admin\Document\ReadDocument;
use SightPress\Core\Tests\Support\Document\DocumentCodecTestCase;
use SightPress\Core\Tests\Support\Document\JsonDocumentCodec;

/**
 * The shared rules of the page editors (ADR-0095) through a test codec: the round-trip properties every codec has
 * ({@see DocumentCodecTestCase}), and what the assembler refuses or asks about.
 */
#[CoversClass(DocumentAssembler::class)]
#[CoversClass(AssemblyState::class)]
#[CoversClass(Assembly::class)]
#[CoversClass(BlockDocument::class)]
#[CoversClass(BlockPlaces::class)]
#[CoversClass(DocumentBlock::class)]
#[CoversClass(DocumentProblem::class)]
#[CoversClass(DocumentText::class)]
#[CoversClass(FieldLine::class)]
#[CoversClass(FieldLines::class)]
#[CoversClass(ReadDocument::class)]
#[UsesNamespace('SightPress\Core')]
final class DocumentAssemblerTest extends DocumentCodecTestCase
{
    protected function codec(BlockTypeCatalogue $types): DocumentCodec
    {
        return new JsonDocumentCodec($types);
    }

    protected function brokenMarker(): string
    {
        return '[{"type": "rich_text"';
    }

    protected function escapedMarker(): string
    {
        return 'Plain [ words';
    }
}
