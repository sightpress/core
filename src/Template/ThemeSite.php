<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use SightPress\Core\Http\CurrentRequest;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContext;

/**
 * The `site` every template sees: `site.multilingual` is whether the site being shown has more than one language
 * (D55). Themes show their language switcher only then; with one language there is nothing about languages at all.
 * Read when a template asks, so a language added a moment ago counts.
 */
final readonly class ThemeSite
{
    public function __construct(private CurrentRequest $request)
    {
    }

    public function isMultilingual(): bool
    {
        return $this->site()?->isMultilingual() ?? false;
    }

    private function site(): ?Site
    {
        $request = $this->request->find();
        $context = $request === null ? null : SiteContext::fromRequest($request);
        if ($context === null) {
            return null;
        }
        $site = $context->container->has(Site::class) ? $context->container->get(Site::class) : null;

        return $site instanceof Site ? $site : $context->site;
    }
}
