<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Module\Privacy\ConsentManager;

/**
 * Consent on the site while nobody is asked for any (D49): core sets only strictly necessary cookies, so there is no
 * banner, no choice to remember and no cookie to remember it in. Every answer is "no", so a module's cookie that needs
 * consent is never set. Consent people give in forms isn't kept yet (GD-7): recording one fails rather than losing it.
 */
final readonly class SiteConsent implements ConsentManager
{
    public function __construct(private PrivacyExtensions $extensions)
    {
    }

    public function purposes(): array
    {
        return $this->extensions->consentPurposes();
    }

    public function allows(ServerRequestInterface $request, string $purpose): bool
    {
        return false;
    }

    public function hasConsented(int $userId, string $purpose): bool
    {
        return false;
    }

    public function record(int $userId, string $purpose, string $textVersion): void
    {
        throw new LogicException(sprintf('The consent for "%s" can\'t be kept: this version of SightPress stores no consent.', $purpose));
    }

    public function withdraw(int $userId, string $purpose): void
    {
        // No consent is kept, so there is none to withdraw.
    }
}
