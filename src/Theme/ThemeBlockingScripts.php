<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No script may hold up the first paint of a page (ADR-0100): every `<script src>` in a theme's templates loads with
 * `defer`, `async` or `type="module"`, so the browser renders the page while it fetches the script. Inline scripts
 * (JSON-LD, speculation rules) fetch nothing and are left alone.
 */
final readonly class ThemeBlockingScripts
{
    /**
     * @param string $templates a folder of Twig templates, such as a theme's `templates/`
     *
     * @return list<string>
     */
    public function problems(string $templates): array
    {
        $templates = rtrim($templates, '/');
        if (!is_dir($templates)) {
            return [];
        }
        $problems = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($templates, FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var SplFileInfo $file */
            if (!str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            $source = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($file->getPathname()));
            preg_match_all('/<script\b((?:[^>{]|\{\{.*?\}\}|\{%.*?%\}|\{)*)>/is', $source, $tags);
            foreach ($tags[1] as $attributes) {
                if (self::blocks($attributes)) {
                    $problems[] = sprintf(
                        'templates/%s loads a script that blocks rendering: add defer (or type="module") to <script%s>.',
                        substr($file->getPathname(), strlen($templates) + 1),
                        rtrim($attributes),
                    );
                }
            }
        }
        sort($problems);

        return $problems;
    }

    private static function blocks(string $attributes): bool
    {
        // Twig expressions can hold anything, a `>` or the word "defer" included: only the markup around them counts.
        $markup = (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}/s', '""', $attributes);

        return preg_match('/\ssrc\s*=/i', $markup) === 1
            && preg_match('/\s(?:defer|async)(?=[\s=\/]|$)|\stype\s*=\s*["\']?module\b/i', $markup) !== 1;
    }
}
