<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant\Serve;

/**
 * Reads a project's `.env` the way Docker Compose's `env_file` does for the plain lines the skeleton's
 * `.env.example` uses: `NAME=value`, optionally after `export `, with the value in single or double quotes or bare
 * (then a ` #` starts a comment). Comment lines, blank lines and anything else are skipped. Only `serve` reads it:
 * on a server the variables come from the process (systemd, Docker, PHP-FPM's pool).
 */
final readonly class DotEnvFile
{
    /**
     * @return array<string, string> the variables, empty when the file doesn't exist or can't be read
     */
    public static function read(string $file): array
    {
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if ($contents === false) {
            return [];
        }
        $variables = [];
        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $value = trim($match[2]);
            if (preg_match('/^"(.*)"$|^\'(.*)\'$/', $value, $quoted) === 1) {
                $value = $quoted[2] ?? $quoted[1];
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $variables[$match[1]] = $value;
        }

        return $variables;
    }
}
