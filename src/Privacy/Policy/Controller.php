<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

/**
 * Who is responsible for the personal data (the controller), as the site's settings say.
 */
final readonly class Controller
{
    public function __construct(
        public string $name,
        public bool $person,
        public ?string $email,
        public ?string $phone,
        public ?string $address,
        public ?string $country,
        public ?string $dpo,
        public ?string $representativeUk,
        public ?string $representativeEu,
    ) {
    }
}
