<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use SightPress\Core\Template\ModuleAssets;
use SightPress\Core\Template\TemplatePaths;

/**
 * Finds a theme's static files (`assets/` of the site theme, then of the default theme, then core's own files for the
 * admin panel) and builds `tokens.css` from the active theme. Under `admin/` it serves the default theme's files and
 * tokens instead, whatever the site's theme: the admin panel always looks the same and keeps its contrast. Under
 * `modules/<module id>/` it serves the files of that module, when it is on for the site ({@see ModuleAssets}). Only
 * known file types inside an `assets/` folder are served; anything else is not found.
 */
final readonly class ThemeAssets
{
    public const string TOKENS = 'tokens.css';

    /** Prefix of the admin panel's files: the default theme's, never the site theme's. */
    public const string ADMIN = 'admin/';

    private const array TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/vnd.microsoft.icon',
        'woff2' => 'font/woff2',
    ];

    public function __construct(
        private Theme $theme,
        private TemplatePaths $paths,
        private TokenStylesheet $stylesheet,
        private ModuleAssets $modules,
        private ThemeLoader $loader = new ThemeLoader(),
    ) {
    }

    /**
     * @param string $path relative path inside `assets/`, for example `css/site.css`
     */
    public function find(string $path): ?ThemeAsset
    {
        $admin = str_starts_with($path, self::ADMIN);
        $path = $admin ? substr($path, strlen(self::ADMIN)) : $path;
        if ($path === self::TOKENS) {
            $tokens = $admin ? $this->loader->load(TemplatePaths::defaultTheme())->tokens : $this->theme->tokens;

            return new ThemeAsset($this->stylesheet->compile($tokens), self::TYPES['css']);
        }

        $type = self::type($path);
        if ($type === null) {
            return null;
        }

        foreach ($this->folders($admin, $path) as $folder => $relative) {
            $root = realpath($folder);
            $file = realpath($folder . '/' . $relative);
            if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
                continue;
            }
            // A real path inside the theme's folder, checked above.
            /** @psalm-suppress TaintedInput */
            $contents = file_get_contents($file);
            if ($contents !== false) {
                return new ThemeAsset($contents, $type);
            }
        }

        return null;
    }

    /**
     * The content type of a file core serves, or null for any other: a known type, and every part of the path starts
     * with a letter, digit, `_` or `-` (so no `..` and no hidden files). {@see PublishedAssets} copies only these.
     *
     * @param string $path relative path inside `assets/`
     */
    public static function type(string $path): ?string
    {
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;

        return $type !== null && preg_match('#^(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*$#', $path) === 1 ? $type : null;
    }

    /**
     * Where to look for a file, in order: folder => path inside it.
     *
     * @return iterable<string, string>
     */
    private function folders(bool $admin, string $path): iterable
    {
        if (str_starts_with($path, ModuleAssets::PREFIX)) {
            [$module, $file] = explode('/', substr($path, strlen(ModuleAssets::PREFIX)), 2) + [1 => ''];
            $folder = $this->modules->folder($module);
            if ($folder !== null) {
                yield $folder => $file;
            }

            return;
        }

        foreach ($admin ? [TemplatePaths::defaultTheme()] : $this->paths->themes as $theme) {
            yield $theme . '/assets' => $path;
        }
        yield TemplatePaths::coreAssets() => $path;
    }
}
