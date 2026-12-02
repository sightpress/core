<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use SightPress\Theme\Template\RequiredTemplates;
use Throwable;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * A site with one language shows nothing about languages (D55): core gives themes an empty `languages` (and
 * `site.multilingual` false) there, and a theme must not show a language switcher then. This renders the shell and
 * each layout the way a one-language site does, with core's functions and partials left empty, and reports any link
 * to another language (an `hreflang` attribute) the theme still shows.
 *
 * A template that can't be rendered this way is skipped: the other checks say what is wrong with it.
 */
final readonly class ThemeLanguageSwitcher
{
    /**
     * @return list<string>
     */
    public function problems(string $directory): array
    {
        $templates = $directory . '/templates';
        if (!is_dir($templates)) {
            return [];
        }
        $twig = self::twig($templates);
        $layouts = glob($templates . '/layouts/*.html.twig');
        $files = [RequiredTemplates::MASTER, ...array_map(static fn (string $file): string => 'layouts/' . basename($file), $layouts === false ? [] : $layouts)];
        $problems = [];
        foreach ($files as $file) {
            try {
                $html = $twig->render($file, [
                    'languages' => [],
                    'site' => ['multilingual' => false],
                    'locale' => 'en-GB',
                    'title' => 'Title',
                    'site_name' => 'Site',
                ]);
            } catch (Throwable) {
                continue;
            }
            if (preg_match('/<[a-z][^>]*\shreflang\s*=/i', $html) === 1) {
                $problems[] = sprintf('templates/%s links to other languages (hreflang) on a site with one language: show the language switcher only when `languages` is not empty.', $file);
                if ($file === RequiredTemplates::MASTER) {
                    // Every layout extends the shell: one problem is enough.
                    break;
                }
            }
        }

        return $problems;
    }

    private static function twig(string $templates): Environment
    {
        // Core's partials (`@seo/…`, `@page/…`) are empty here: only the theme's own markup is checked.
        $twig = new Environment(new ChainLoader([new FilesystemLoader([$templates]), new EmptyCorePartials()]), ['autoescape' => 'html', 'strict_variables' => false]);
        $twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (mixed ...$arguments): string => $name === 't' && is_string($arguments[0] ?? null) ? $arguments[0] : ''));
        $twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (mixed ...$arguments): string => ''));

        return $twig;
    }
}
