<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Social;

use SightPress\Module\Block\BlockIcon;

/**
 * The brand icons core ships (`resources/icons/social`); modules add theirs through the block type registrar.
 */
final class SocialIcons
{
    /** The icon of a link no brand icon stands for. Never a wrong logo. */
    public const string GENERIC = 'link';

    /**
     * @return list<BlockIcon>
     */
    public static function all(): array
    {
        $directory = dirname(__DIR__, 3) . '/resources/icons/social';
        $icons = [new BlockIcon(self::GENERIC, 'Link', $directory . '/link.svg')];
        foreach (self::brands() as $name => $brand) {
            $icons[] = new BlockIcon($name, $brand['label'], $directory . '/' . $name . '.svg', $brand['hosts'], $brand['colour']);
        }

        return $icons;
    }

    /**
     * @return array<string, array{label: string, hosts: list<string>, colour: string, source: string, checked: string}>
     */
    public static function brands(): array
    {
        /** @var array<string, array{label: string, hosts: list<string>, colour: string, source: string, checked: string}> */
        return require dirname(__DIR__, 3) . '/resources/icons/social/brands.php';
    }
}
