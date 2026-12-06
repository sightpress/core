<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Markdown;

use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Template\Message;

/**
 * What {@see MarkdownCodec} notes while it reads a document: whether it found a marker, the problems and what was
 * taken out.
 *
 * @internal
 */
final class MarkdownReading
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
     * @param list<Message>         $removed
     */
    public function add(array $problems, array $removed): void
    {
        $this->problems = [...$this->problems, ...$problems];
        $this->removed = [...$this->removed, ...$removed];
    }
}
