<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use SightPress\Core\Theme\Contract\BlockColours;

/**
 * Checks a colour against the backgrounds blocks can have on the site's theme ({@see ThemeValidator::BLOCK_BACKGROUNDS}).
 */
final readonly class ThemeBlockColours implements BlockColours
{
    public function __construct(private Theme $theme)
    {
    }

    public function hardToSeeOn(string $hex): array
    {
        $colour = Color::fromHex($hex);
        $hard = [];
        foreach (['base' => [['background'], []]] + ThemeValidator::BLOCK_BACKGROUNDS as $name => [$backgrounds]) {
            foreach (ColorMode::cases() as $mode) {
                $background = null;
                foreach ($backgrounds as $candidate) {
                    $background ??= $this->theme->tokens->color($candidate, $mode);
                }
                if ($background !== null && $colour->contrastWith($background) < ContrastUse::Ui->minimum()) {
                    $hard[] = (in_array($mode, [ColorMode::Dark, ColorMode::DarkMore], true) ? 'dark-' : 'light-') . $name;
                }
            }
        }

        return array_values(array_unique($hard));
    }
}
