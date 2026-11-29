<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Contract;

use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Template\Message as CoreMessage;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Text\Message;

/**
 * The texts modules declare about personal data (labels, purposes, notes, what is sent to a processor), translated in
 * the module's own domain (GD-3, GD-5).
 */
final readonly class PrivacyText
{
    public function __construct(
        private Translations $translations,
        private Site $site,
    ) {
    }

    public function locale(ServerRequestInterface $request): string
    {
        return Viewer::fromRequest($request, new Viewer($this->site->defaultLocale, $this->site->defaultTimezone))->locale;
    }

    /**
     * One of core's own texts, for a theme layout that shows its title as it is.
     */
    public function core(CoreMessage $message, string $locale): string
    {
        return $this->translations->translate($message, [], $locale);
    }

    public function translate(Message $message, string $locale): string
    {
        return $this->translations->translate(new CoreMessage($message->text, $message->parameters), [], $locale, $message->domain);
    }
}
