<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Social;

use SightPress\Core\Block\Html;
use SightPress\Core\Content\BlockIconCatalogue;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Module\Block\BlockIcon;

/**
 * The profiles on other sites the site settings list, each with its icon and name: the icon whose host is the link's,
 * or the one the block names for that link, else the generic one; the name the block gives, else the icon's, else the
 * link's host. Links that would have the same name get the end of their address too, so they can be told apart.
 */
final readonly class SocialLinks
{
    public function __construct(private SiteSettings $settings, private BlockIconCatalogue $icons)
    {
    }

    /**
     * @param array<string, mixed> $data the block's data
     *
     * @return list<array{url: string, name: string, icon: ?BlockIcon}>
     */
    public function links(array $data): array
    {
        $changes = [];
        foreach (Html::items($data, 'changes') as $change) {
            $changes[rtrim(Html::text($change, 'url'), '/')] = $change;
        }
        $links = [];
        foreach (SiteProfile::read($this->settings)->sameAs as $url) {
            $change = $changes[rtrim($url, '/')] ?? [];
            $icon = $this->icons->get(Html::text($change, 'icon')) ?? $this->icons->forUrl($url) ?? $this->icons->get(SocialIcons::GENERIC);
            $label = trim(Html::text($change, 'label'));
            if ($label === '') {
                $label = $icon === null || $icon->name === SocialIcons::GENERIC ? (string) preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST)) : $icon->label;
            }
            $links[] = ['url' => $url, 'name' => $label, 'icon' => $icon];
        }
        $counts = array_count_values(array_column($links, 'name'));

        return array_map(static function (array $link) use ($counts): array {
            $end = basename(rtrim((string) parse_url($link['url'], PHP_URL_PATH), '/'));
            if ($counts[$link['name']] > 1 && $end !== '') {
                $link['name'] .= ' (' . $end . ')';
            }

            return $link;
        }, $links);
    }
}
