<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

/**
 * The blocks of a long page (H-2.9), for the editor's tests at scale: headings, text, lists, quotes, callouts,
 * questions, buttons and code in turn, and a picture every tenth block when there is one to show.
 */
final class ManyBlocks
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function blocks(int $count, ?int $picture = null): array
    {
        $blocks = [];
        for ($n = 1; $n <= $count; ++$n) {
            $blocks[] = match ($n % 10) {
                1 => ['type' => 'heading', 'version' => 1, 'data' => ['text' => sprintf('Part %d', $n), 'level' => 2]],
                2, 6 => ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => sprintf('<p>Paragraph %d of the long page, with <strong>a few words</strong> in bold.</p>', $n)]],
                3 => ['type' => 'list', 'version' => 1, 'data' => ['style' => 'bulleted', 'items' => [['text' => sprintf('Point %d', $n)], ['text' => 'Another point']]]],
                4 => ['type' => 'quote', 'version' => 1, 'data' => ['text' => sprintf('Quote %d: reading opens doors.', $n), 'name' => 'Amina Yusuf']],
                5 => ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'info', 'html' => sprintf('<p>Note %d.</p>', $n)]],
                7 => ['type' => 'faq', 'version' => 1, 'data' => ['items' => [['question' => sprintf('Question %d?', $n), 'answer' => '<p>An answer.</p>']]]],
                8 => ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => sprintf('Action %d', $n), 'url' => '/', 'style' => 'primary']],
                9 => ['type' => 'code', 'version' => 1, 'data' => ['variants' => [['language' => 'php', 'code' => sprintf("echo %d;", $n)]]]],
                default => $picture === null
                    ? ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => sprintf('<p>Paragraph %d.</p>', $n)]]
                    : ['type' => 'image', 'version' => 1, 'data' => ['media' => $picture, 'alt' => sprintf('Picture %d', $n)]],
            };
        }

        return $blocks;
    }
}
