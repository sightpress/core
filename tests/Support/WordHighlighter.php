<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Module\Block\CodeHighlighter;
use SightPress\Module\Block\CodeToken;
use SightPress\Module\Block\CodeTokenKind;

/**
 * A highlighter that makes every letter a keyword.
 */
final class WordHighlighter implements CodeHighlighter
{
    public function highlight(string $code, string $language): iterable
    {
        foreach (explode(' ', $code) as $index => $word) {
            if ($index > 0) {
                yield new CodeToken(' ');
            }
            yield new CodeToken($word, ctype_alpha($word) ? CodeTokenKind::Keyword : null);
        }
    }
}
