<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

/**
 * What the reference calls each core module, in the order the pages list them. A module that isn't named here is
 * listed last under its id.
 */
final class Modules
{
    private const array TITLES = [
        'site' => 'websites (site)',
        'auth' => 'sign-in (auth)',
        'user' => 'accounts (user)',
        'rbac' => 'roles and permissions (rbac)',
        'people' => 'people (people)',
        'page' => 'pages (page)',
        'page_admin' => 'the page editor (page_admin)',
        'block' => 'blocks (block)',
        'contact' => 'the contact form (contact)',
        'menu' => 'menus (menu)',
        'media' => 'files and media (media)',
        'media_admin' => 'the media library (media_admin)',
        'theme' => 'themes (theme)',
        'branding' => 'branding (branding)',
        'seo' => 'search engines and AI readers (seo)',
        'cache' => 'performance (cache)',
        'features' => 'optional features (features)',
        'admin' => 'the admin panel (admin)',
        'privacy' => 'privacy (privacy)',
        'audit' => 'the audit log (audit)',
        'search' => 'site search (search, optional)',
        'analytics' => 'analytics (analytics, optional)',
        'assistant' => 'the AI assistant (assistant, optional)',
        'sms' => 'text messages (sms, optional)',
    ];

    public static function title(string $module): string
    {
        return self::TITLES[$module] ?? sprintf('the module %s', $module);
    }

    /**
     * @param list<string> $modules
     *
     * @return list<string>
     */
    public static function sorted(array $modules): array
    {
        $order = array_flip(array_keys(self::TITLES));
        usort($modules, static fn (string $a, string $b): int => [$order[$a] ?? PHP_INT_MAX, $a] <=> [$order[$b] ?? PHP_INT_MAX, $b]);

        return $modules;
    }
}
