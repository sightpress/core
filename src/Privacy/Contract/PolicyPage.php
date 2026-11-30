<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Contract;

use SightPress\Core\Page\Contract\PageLink;
use SightPress\Core\Page\Contract\PageLinks;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tenant\Site;

/**
 * The page that is the site's Privacy Policy (GD-7): the one chosen on *Settings → Privacy*, else the Privacy page the
 * site was made with. Forms that ask for personal data link to it.
 */
final readonly class PolicyPage
{
    public const string SETTING = 'privacy.policy_page';

    public function __construct(
        private SiteSettings $settings,
        private PageLinks $links,
        private Site $site,
    ) {
    }

    public function id(): ?int
    {
        $chosen = $this->settings->get(self::SETTING);
        if ($chosen !== null && preg_match('/^[1-9]\d{0,9}$/', $chosen) === 1) {
            return (int) $chosen;
        }
        $starter = json_decode($this->settings->get(StarterContent::SETTING) ?? '', true);
        $pages = is_array($starter) ? $starter['pages'] ?? null : null;
        $id = is_array($pages) ? $pages['privacy'] ?? null : null;

        return is_int($id) ? $id : null;
    }

    /**
     * Its address in the language, or in the site's main one when it isn't published in that; null when the person
     * reading can't open it in either.
     */
    public function url(string $locale, bool $signedIn): ?string
    {
        $id = $this->id();
        if ($id === null) {
            return null;
        }
        foreach (array_unique([$locale, $this->site->defaultLocale]) as $candidate) {
            $link = $this->links->find([$id], $candidate)[$id] ?? null;
            if ($link instanceof PageLink && ($link->public || ($signedIn && $link->published))) {
                return $link->url;
            }
        }

        return null;
    }
}
