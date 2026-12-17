<?php

/**
 * Router for PHP's built-in server, started by `bin/sightpress serve` (H-3.3): trying SightPress on a laptop, never
 * production. It follows the shipped nginx config: a file in public/ is sent as it is, every other address goes to
 * public/index.php, and these get a plain 404 without reaching SightPress:
 *
 *  - any part of the address starting with a dot (`.env`, `.git/`), except `/.well-known/`;
 *  - any PHP file other than index.php;
 *  - the project folders that must never be served (`sites/`, `config/`, `var/`, `vendor/`), and anything that
 *    resolves outside public/ (a symbolic link, `..`).
 */

declare(strict_types=1);

return (static function (): bool {
    $root = realpath((string) $_SERVER['DOCUMENT_ROOT']);
    $path = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));
    $segments = array_values(array_filter(explode('/', str_replace('\\', '/', $path)), static fn (string $part): bool => $part !== ''));
    $refuse = static function (): bool {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo "Not found.\n";

        return true;
    };

    if ($root === false) {
        return $refuse();
    }
    foreach ($segments as $index => $segment) {
        if ($segment === '..' || (str_starts_with($segment, '.') && !($index === 0 && $segment === '.well-known'))) {
            return $refuse();
        }
    }
    if (in_array(strtolower($segments[0] ?? ''), ['sites', 'config', 'var', 'vendor'], true)) {
        return $refuse();
    }

    $file = realpath($root . '/' . implode('/', $segments));
    if ($file !== false && $file !== $root && is_file($file)) {
        if (!str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return $refuse();
        }
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
            return false; // The built-in server sends the file.
        }
        if ($file !== $root . DIRECTORY_SEPARATOR . 'index.php') {
            return $refuse();
        }
    }

    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root . DIRECTORY_SEPARATOR . 'index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    require $root . DIRECTORY_SEPARATOR . 'index.php';

    return true;
})();
