<?php

declare(strict_types=1);

namespace SightPress\Core\Admin;

use SightPress\Core\Template\LanguageChoices;
use SightPress\Core\Template\ViewerPreferences;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Template\Translations;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Template\Message;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Navigation\AdminNavigation;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\Accounts;

final readonly class AdminShell implements AdminScreens
{
    public function __construct(
        private TemplateRenderer $templates,
        private ResponseFactoryInterface $responses,
        private AdminNavigation $navigation,
        private Accounts $accounts,
        private Site $site,
        private Translations $translations,
    ) {
    }

    /**
     * The admin panel is in the person's own language (the closest one it is translated into), otherwise in the
     * tenant's admin language, en-GB by default (ADR-0007): not in the site's.
     */
    public function viewer(ServerRequestInterface $request): Viewer
    {
        $own = $request->getAttribute(ViewerPreferences::class);
        $locale = $own instanceof ViewerPreferences ? ($own->locale ?? '') : '';
        $timezone = $own instanceof ViewerPreferences ? ($own->timezone ?? '') : '';

        $default = $this->translations->defaultLocale();

        return new Viewer($locale !== '' ? $locale : ($default !== '' ? $default : Translations::SOURCE_LOCALE), $timezone === '' ? $this->site->defaultTimezone : $timezone);
    }

    public function render(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        $form = $context['form'] ?? null;
        $account = $actor->userId === null ? null : $this->accounts->findAccount($actor->userId);
        $viewer = $this->viewer($request);
        $request = $request->withAttribute(Viewer::class, $viewer);

        return $this->templates
            ->response($request, $template, $context + [
                'site_name' => $this->site->name,
                'messages' => Flash::take(Session::fromRequest($request)),
                'admin_nav' => $this->navigation->for($actor->permissions(), $request->getUri()->getPath()),
                'admin_user_name' => $account?->effectiveName(),
                'error_count' => $form instanceof Form ? count($form->errors()) : 0,
                'admin_languages' => LanguageChoices::of($this->translations->locales()),
                'admin_language' => $this->translations->catalogueLocale($viewer->locale),
                'admin_display' => self::display($request),
            ], $status)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function redirect(ServerRequestInterface $request, string $path, string|Message|null $message = null): ResponseInterface
    {
        if ($message !== null) {
            Flash::add(Session::fromRequest($request), $message);
        }

        // Callers pass a path of this site that they built or checked (AssistantAsk::adminPath(),
        // RequestTooLargeException::backFrom()); the PSR-7 library refuses a line break in a header.
        /** @psalm-suppress TaintedInput */
        return $this->responses->createResponse(303)
            ->withHeader('Location', $path)
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The classes on `<html>` for the person's admin preferences (*My account*): plain CSS, no script needed.
     */
    private static function display(ServerRequestInterface $request): string
    {
        $own = $request->getAttribute(ViewerPreferences::class);
        if (!$own instanceof ViewerPreferences) {
            return '';
        }

        return implode(' ', array_keys(array_filter(['admin-reduced-motion' => $own->reducedMotion, 'admin-larger-text' => $own->largerText])));
    }
}
