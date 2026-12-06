<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Text;

use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Template\Message;

/**
 * What {@see TextCodec} notes while it reads a document: whether it found a marker, the problems and what was taken
 * out.
 *
 * @internal
 */
final class TextReading
{
    public bool $marked = false;

    /** @var list<DocumentProblem> */
    public array $problems = [];

    /** @var list<Message> */
    public array $removed = [];

    public function problem(int $line, Message $message, ?Message $block = null): void
    {
        $this->problems[] = new DocumentProblem($line, $message, $block);
    }

    /**
     * @param list<DocumentProblem> $problems
     */
    public function add(array $problems): void
    {
        $this->problems = [...$this->problems, ...$problems];
    }
}
