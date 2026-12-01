<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Module\Block\CodeHighlighter;
use SightPress\Module\Block\CodeToken;
use RuntimeException;

/**
 * A highlighter that changes the code, and fails on the word "fail".
 */
final class LosingHighlighter implements CodeHighlighter
{
    public function highlight(string $code, string $language): iterable
    {
        if ($code === 'fail') {
            throw new RuntimeException('No.');
        }

        return [new CodeToken(strtoupper($code))];
    }
}
