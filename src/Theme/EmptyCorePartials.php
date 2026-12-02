<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Core's partials (`@seo/…`, `@page/…`) as empty templates, for checks that render only a theme's own markup
 * ({@see ThemeLanguageSwitcher}).
 */
final class EmptyCorePartials implements LoaderInterface
{
    public function getSourceContext(string $name): Source
    {
        return new Source('', $name);
    }

    public function getCacheKey(string $name): string
    {
        return $name;
    }

    public function isFresh(string $name, int $time): bool
    {
        return true;
    }

    public function exists(string $name): bool
    {
        return str_starts_with($name, '@');
    }
}
