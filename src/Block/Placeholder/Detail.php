<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Placeholder;

use SightPress\Core\Template\Message;
use SightPress\Module\Placeholder\Placeholder;
use SightPress\Module\Placeholder\PlaceholderType;

/**
 * One detail editors can put in text: core's, or a module's placeholder.
 */
final readonly class Detail
{
    /**
     * @param non-empty-string $name
     * @param string           $domain the translation domain of its texts
     */
    public function __construct(
        public string $name,
        public Message $label,
        public Message $description,
        public PlaceholderType $type = PlaceholderType::Text,
        public bool $personal = false,
        public string $domain = 'messages',
        public ?Placeholder $placeholder = null,
        public ?string $module = null,
    ) {
    }
}
