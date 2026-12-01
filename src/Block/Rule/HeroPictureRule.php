<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Rule;

use SightPress\Core\Block\Type\HeroBlock;
use SightPress\Module\Block\A11yRule;

/**
 * A hero's picture beside its text needs alt text ({@see ImageAltRule}); behind the text it is only decoration.
 */
final class HeroPictureRule implements A11yRule
{
    public function check(array $data): array
    {
        $beside = in_array($data['layout'] ?? null, [HeroBlock::IMAGE_START, HeroBlock::IMAGE_END], true);

        return $beside && is_int($data['media'] ?? null) ? new ImageAltRule()->check($data) : [];
    }
}
