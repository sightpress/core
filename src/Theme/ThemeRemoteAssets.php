<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds what a theme would load from another server (GD-6, D49): `@import`, `url(…)` and `image-set(…)` in its CSS, in
 * `<style>` and `style="…"`, in SVG files and in the values of `theme.json`; and scripts, stylesheets, fonts, images,
 * frames and media in its templates. The public Content Security Policy blocks all of them, so a theme that needs one
 * would look broken, and without the policy it would tell that server who reads the site. Links people follow
 * (`<a href>`) and facts about the page (`<link rel="canonical">`) load nothing and are fine.
 *
 * It reads the source, so an address put together while a page is made isn't seen; the policy still blocks it.
 */
final readonly class ThemeRemoteAssets
{
    /** An address on another server: a scheme that fetches, or `//host` (browsers read `\` as `/`). */
    private const string REMOTE = '#^\s*(?:(?:https?|ftp|wss?):|[/\\\\]{2})#i';

    /** Kinds of `<link>` that make the browser fetch or connect. */
    private const array FETCHING_RELS = ['stylesheet', 'preload', 'modulepreload', 'prefetch', 'prerender', 'preconnect', 'dns-prefetch', 'icon', 'apple-touch-icon', 'mask-icon', 'manifest'];

    /** tag => attributes that hold an address it loads */
    private const array LOADING = [
        'script' => ['src', 'href', 'xlink:href'],
        'link' => ['href', 'imagesrcset'],
        'img' => ['src', 'srcset'],
        'source' => ['src', 'srcset'],
        'video' => ['src', 'poster'],
        'audio' => ['src'],
        'track' => ['src'],
        'iframe' => ['src'],
        'embed' => ['src'],
        'object' => ['data'],
        'input' => ['src'],
        'image' => ['href', 'xlink:href'],
        'feimage' => ['href', 'xlink:href'],
        'use' => ['href', 'xlink:href'],
    ];

    /** Attributes that hold CSS, the last ones in SVG. */
    private const array STYLED = ['style', 'fill', 'stroke', 'filter', 'mask', 'clip-path'];

    /** A Twig expression or tag, or a quoted text that may hold some, or anything else up to the end of the tag. */
    private const string TAG = '~<([a-z][a-z0-9:-]*)((?:\{\{.*?\}\}|\{%.*?%\}|"(?:\{\{.*?\}\}|\{%.*?%\}|[^"{]++|\{)*+"|\'(?:\{\{.*?\}\}|\{%.*?%\}|[^\'{]++|\{)*+\'|[^>"\'{]++|\{)*+)>~is';

    private const string ATTRIBUTE = '~([a-z][a-z0-9:-]*)\s*=\s*(?:"((?:\{\{.*?\}\}|\{%.*?%\}|[^"{]++|\{)*+)"|\'((?:\{\{.*?\}\}|\{%.*?%\}|[^\'{]++|\{)*+)\'|([^\s"\'>{]+))~is';

    /**
     * @return list<string> what to change, each naming the file and the line
     */
    public function problems(Theme $theme): array
    {
        $problems = [];
        foreach (['assets', 'templates'] as $folder) {
            foreach (self::files($theme->directory . '/' . $folder) as $path) {
                $relative = substr($path, strlen($theme->directory) + 1);
                $source = (string) file_get_contents($path);
                $found = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                    'css' => self::css($source),
                    'svg', 'twig', 'html' => self::markup($source),
                    default => [],
                };
                foreach ($found as [$line, $what]) {
                    $problems[] = self::problem($relative . ' line ' . $line, $what);
                }
            }
        }
        foreach ($theme->tokens->values as $group => $values) {
            foreach ($values as $name => $value) {
                foreach (self::css($value) as [, $what]) {
                    $problems[] = self::problem(sprintf('%s ("%s.%s")', ThemeLoader::MANIFEST, $group, $name), $what);
                }
            }
        }

        return $problems;
    }

    private static function problem(string $where, string $what): string
    {
        return sprintf('%s loads %s from another server, which would learn who reads the site and is blocked on every page. Put the file in the theme\'s assets/ folder and use that copy.', $where, $what);
    }

    /**
     * @return list<string> the folder's files, sorted
     */
    private static function files(string $folder): array
    {
        if (!is_dir($folder)) {
            return [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<array{int, string}> the line, and what it loads
     */
    private static function css(string $source): array
    {
        // Texts first, so "/*" in one isn't a comment. A namespace is a name: nothing is loaded from it.
        $source = self::unescaped(self::blank('~(?:"(?:\\\\.|[^"\\\\\n])*+"|\'(?:\\\\.|[^\'\\\\\n])*+\')(*SKIP)(*FAIL)|/\*.*?(?:\*/|\z)|@namespace\b[^;]*+;~is', $source));
        $found = [];
        $pattern = '~@import\s*(?:(?:url|src)\(\s*)?(["\']?)(?<import>[^"\'\s);]+)|\b(?:url|src)\(\s*(["\']?)(?<url>[^"\')]+)|image-set\((?<set>(?:[^()]|\([^()]*\))*+)\)~i';
        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            $import = $match['import'][0] ?? null;
            $addresses = [$import ?? $match['url'][0] ?? ''];
            if (preg_match_all('~["\']([^"\']+)["\']|url\(\s*([^"\')]+)~i', $match['set'][0] ?? '', $set) > 0) {
                $addresses = [...$set[1], ...$set[2]];
            }
            foreach ($addresses as $address) {
                if (self::isRemote($address)) {
                    $found[] = [self::line($source, (int) $match[0][1]), ($import !== null ? '@import ' : '') . trim($address)];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{int, string}> the line, and what it loads
     */
    private static function markup(string $source): array
    {
        $source = self::blank('~\{#.*?#\}|<!--.*?-->~s', $source);
        $found = [];
        preg_match_all(self::TAG, $source, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            $name = strtolower($tag[1][0]);
            $attributes = self::attributes($tag[2][0]);
            $loads = $name !== 'link' || array_intersect(self::FETCHING_RELS, explode(' ', (string) preg_replace('/\s+/', ' ', strtolower($attributes['rel'] ?? '')))) !== [];
            foreach ($loads ? self::LOADING[$name] ?? [] : [] as $attribute) {
                foreach (self::addresses($attribute, $attributes[$attribute] ?? '') as $address) {
                    if (self::isRemote($address)) {
                        $found[] = [self::line($source, $tag[0][1]), '<' . $name . '> ' . trim($address)];
                    }
                }
            }
            foreach (self::STYLED as $attribute) {
                foreach (self::css($attributes[$attribute] ?? '') as [, $what]) {
                    $found[] = [self::line($source, $tag[0][1]), $what];
                }
            }
        }
        preg_match_all('~<style\b[^>]*>(.*?)</style~is', $source, $styles, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($styles as $style) {
            foreach (self::css($style[1][0]) as [$line, $what]) {
                $found[] = [self::line($source, $style[1][1]) + $line - 1, $what];
            }
        }

        return $found;
    }

    /**
     * @return array<string, string> lower-case name => value
     */
    private static function attributes(string $source): array
    {
        $attributes = [];
        preg_match_all(self::ATTRIBUTE, $source, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $value = implode('', array_slice($match, 2));
            $attributes[strtolower($match[1])] ??= html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $attributes;
    }

    /**
     * The addresses an attribute holds: several in a `srcset`, and those written as texts in a Twig expression.
     *
     * @return list<string>
     */
    private static function addresses(string $attribute, string $value): array
    {
        $addresses = str_ends_with($attribute, 'srcset') ? explode(',', $value) : [$value];
        if (preg_match('~^\s*\{\{(.*)\}\}~s', $value, $expression) === 1) {
            preg_match_all('~["\']([^"\']+)["\']~', $expression[1], $texts);
            array_push($addresses, ...$texts[1]);
        }

        return $addresses;
    }

    private static function isRemote(string $address): bool
    {
        return preg_match(self::REMOTE, $address) === 1;
    }

    /**
     * CSS with its escapes (`\68 ttps:`, `u\rl(`) read, except escaped quotes, which would end a text.
     */
    private static function unescaped(string $css): string
    {
        $css = (string) preg_replace_callback(
            '/\\\\([0-9a-f]{1,6})\s?/i',
            static fn (array $match): string => ($code = (int) hexdec($match[1])) > 32 && $code < 127 ? chr($code) : ' ',
            $css,
        );

        return (string) preg_replace('/\\\\([^\\\\"\'\n])/', '$1', $css);
    }

    private static function line(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, $offset) + 1;
    }

    /**
     * The source with every match blanked out, line breaks kept.
     */
    private static function blank(string $pattern, string $source): string
    {
        return (string) preg_replace_callback($pattern, static fn (array $match): string => (string) preg_replace('/[^\n]/', ' ', $match[0]), $source);
    }
}
