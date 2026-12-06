<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Markdown;

use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Node;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Template\Message;

/**
 * What {@see MarkdownText} notes while it reads one block's Markdown: the problems and what it took out, each on the
 * line of the document it is on.
 *
 * @internal
 */
final class MarkdownState
{
    /** @var list<DocumentProblem> */
    public array $problems = [];

    /** @var list<Message> */
    public array $removed = [];

    /**
     * @param int $offset added to the Markdown's own line numbers to give the document's
     */
    public function __construct(private readonly int $offset, private readonly ?Message $block = null)
    {
    }

    public function problem(Node $node, Message $message): string
    {
        $this->problems[] = new DocumentProblem($this->line($node), $message, $this->block);

        return '';
    }

    public function took(Node $node, Message $what): string
    {
        $this->removed[] = $this->block === null
            ? new Message('Line {line}: {what}.', ['line' => $this->line($node), 'what' => $what])
            : new Message('Line {line}, {block}: {what}.', ['line' => $this->line($node), 'block' => $this->block, 'what' => $what]);

        return '';
    }

    private function line(Node $node): int
    {
        $at = $node;
        while ((!$at instanceof AbstractBlock || $at->getStartLine() === null) && $at->parent() !== null) {
            $at = $at->parent();
        }

        return ($at instanceof AbstractBlock ? (int) $at->getStartLine() : 1) + $this->offset;
    }
}
