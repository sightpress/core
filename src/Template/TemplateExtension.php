<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use DateTimeInterface;
use InvalidArgumentException;
use SightPress\Core\Template\Format\CurrencyFormats;
use SightPress\Core\Template\Format\IntlLocaleFormats;
use SightPress\Module\Locale\NameWidth;
use SightPress\Module\Money\Money;
use SightPress\Module\Money\MoneyFormatter;
use SightPress\Core\Http\Csrf\CsrfTokens;
use SightPress\Core\Http\CurrentRequest;
use SightPress\Core\Http\Security\CspNonce;
use SightPress\Core\Http\Security\GrantedPermissions;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Privacy\Contract\PolicyPage;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Tenant\SiteContext;
use SightPress\Core\User\Entity\User;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Core's template functions and filters:
 *
 * - `asset(path)`: URL of a theme file;
 * - `t(message, parameters)`: the message (a text or a {@see Message}) in the viewer's language;
 * - `can(permission)`: whether the viewer holds a permission;
 * - `csp_nonce()`: the nonce every inline `<script>` and `<style>` needs;
 * - `csrf_fields()`: the hidden CSRF fields every `POST` form needs;
 * - `current_locale()`: the viewer's language, for example `en-GB`;
 * - `interface_locale()`: the region whose wording the viewer gets ({@see Translations::catalogueLocale()}): the
 *   viewer's language when it is offered, else the admin language; the `lang` of screens and emails written in it;
 * - `current_path()`: the path and query of the page being shown;
 * - `text_direction(locale)`: `rtl` for right-to-left scripts, otherwise `ltr`;
 * - `privacy_policy_url()`: the address of the site's Privacy Policy, or null when the viewer can't open it (GD-7);
 * - `module_enabled(id)`: whether a module is on for the site being shown (ADR-0034);
 * - `image_attributes(image, options)`: the attributes of an `<img>` with its size, smaller copies and when it loads
 *   (ADR-0099, {@see ImageAttributes::forTemplate()});
 * - `name|person_name`: a person's name; *Former user* for someone whose account was deleted, in the viewer's language;
 * - `value|user_datetime(style)` and `value|user_date(style)`: a UTC date in the viewer's time zone and language.
 *
 * Dates, numbers and money in the format locale (D54, {@see FormatLocale}), for core's templates and themes:
 *
 * - `value|format_date(style)`, `value|format_time(style)`, `value|format_datetime(dateStyle, timeStyle)`: a date in
 *   the viewer's time zone; styles are `full`, `long`, `medium` and `short`;
 * - `value|format_number(fractionDigits)`, `ratio|format_percent(fractionDigits)`, `bytes|format_file_size`;
 * - `money|format_money`: a {@see \SightPress\Module\Money\Money} in its own currency's format, never the locale's;
 * - `month_name(month, width, standAlone)` and `weekday_name(isoDay, width, standAlone)`: widths are `wide`,
 *   `abbreviated` and `narrow`; `first_day_of_week()`: 1 for Monday … 7 for Sunday;
 * - `date_example(withTime)`: a parameter for `t()` that shows a date field's expected form ({@see DateExample}).
 *
 * And one global, `site`: `site.multilingual` says whether the site has more than one language ({@see ThemeSite}).
 */
final class TemplateExtension extends AbstractExtension implements GlobalsInterface
{
    public function __construct(
        private readonly CurrentRequest $request,
        private readonly AssetUrls $assets,
        private readonly Translations $translations,
        private readonly DateFormatter $dates,
        private readonly Viewer $defaultViewer,
        private readonly ?ModuleRegistry $modules = null,
        private readonly MoneyFormatter $money = new CurrencyFormats(),
    ) {
    }

    /**
     * @return array{site: ThemeSite}
     */
    public function getGlobals(): array
    {
        return ['site' => new ThemeSite($this->request)];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('asset', $this->assets->url(...)),
            new TwigFunction('t', $this->translate(...)),
            new TwigFunction('can', $this->can(...)),
            new TwigFunction('csp_nonce', $this->cspNonce(...)),
            new TwigFunction('csrf_fields', $this->csrfFields(...), ['is_safe' => ['html']]),
            new TwigFunction('current_locale', $this->currentLocale(...)),
            new TwigFunction('interface_locale', $this->interfaceLocale(...)),
            new TwigFunction('text_direction', TextDirection::of(...)),
            new TwigFunction('current_path', $this->currentPath(...)),
            new TwigFunction('privacy_policy_url', $this->privacyPolicyUrl(...)),
            new TwigFunction('module_enabled', $this->moduleEnabled(...)),
            new TwigFunction('month_name', $this->monthName(...)),
            new TwigFunction('weekday_name', $this->weekdayName(...)),
            new TwigFunction('date_example', static fn (bool $withTime = false): DateExample => new DateExample($withTime)),
            new TwigFunction('first_day_of_week', fn (): int => $this->formats()->firstDayOfWeek()),
            new TwigFunction('image_attributes', ImageAttributes::forTemplate(...), ['is_safe' => ['html']]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('user_datetime', $this->userDateTime(...)),
            new TwigFilter('person_name', $this->personName(...)),
            new TwigFilter('user_date', $this->userDate(...)),
            new TwigFilter('format_date', $this->formatDate(...)),
            new TwigFilter('format_time', $this->formatTime(...)),
            new TwigFilter('format_datetime', $this->formatDateTime(...)),
            new TwigFilter('format_number', $this->formatNumber(...)),
            new TwigFilter('format_percent', $this->formatPercent(...)),
            new TwigFilter('format_file_size', $this->formatFileSize(...)),
            new TwigFilter('format_money', $this->formatMoney(...)),
        ];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function translate(Message|LanguageName|string|null $message, array $parameters = [], string $domain = 'messages'): string
    {
        if ($message === null || $message === '') {
            return '';
        }

        return $this->translations->translate($message, $parameters, $this->viewer()->locale, $domain);
    }

    public function personName(?string $name): ?string
    {
        return $name === User::FORMER_USER ? $this->translate(new Message('Former user')) : $name;
    }

    public function can(string $permission): bool
    {
        return GrantedPermissions::fromRequest($this->request->get())->has($permission);
    }

    public function cspNonce(): string
    {
        return CspNonce::fromRequest($this->request->get())->value;
    }

    /**
     * Two hidden inputs; every value is escaped here because the function's output is marked safe.
     */
    public function csrfFields(): string
    {
        $token = CsrfTokens::fromRequest($this->request->get())->token();
        $input = static fn (string $name, string $value): string => sprintf(
            '<input type="hidden" name="%s" value="%s">',
            htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
        );

        return $input($token->nameKey, $token->name) . $input($token->valueKey, $token->value);
    }

    /**
     * The path and query of the page being shown, for forms that bring people back to it.
     */
    public function currentPath(): string
    {
        $uri = $this->request->get()->getUri();

        return $uri->getPath() . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery());
    }

    /**
     * Whether a module is on for the site of the request being handled; without a site, whether the tenant loaded it.
     */
    public function moduleEnabled(string $module): bool
    {
        $request = $this->request->find();
        $site = $request === null ? null : SiteContext::fromRequest($request);
        if ($site !== null) {
            return Services::get($site->container, ModuleRegistry::class)->has($module);
        }

        return $this->modules?->has($module) ?? false;
    }

    public function privacyPolicyUrl(): ?string
    {
        $request = $this->request->find();
        $site = $request === null ? null : SiteContext::fromRequest($request);
        if ($request === null || $site === null || !$site->container->has(PolicyPage::class)) {
            return null;
        }

        return Services::get($site->container, PolicyPage::class)->url($this->viewer()->locale, Actor::fromRequest($request)->isSignedIn());
    }

    public function currentLocale(): string
    {
        return $this->viewer()->locale;
    }

    public function interfaceLocale(): string
    {
        return $this->translations->catalogueLocale($this->viewer()->locale);
    }

    public function userDateTime(?DateTimeInterface $value, string $style = 'medium'): string
    {
        return $this->dates->dateTime($value, $this->viewer(), $style);
    }

    public function userDate(?DateTimeInterface $value, string $style = 'long'): string
    {
        return $this->dates->date($value, $this->viewer(), $style);
    }

    public function formatDate(?DateTimeInterface $value, string $style = 'long'): string
    {
        return $value === null ? '' : $this->formats()->date($value, DateFormatter::style($style));
    }

    public function formatTime(?DateTimeInterface $value, string $style = 'short'): string
    {
        return $value === null ? '' : $this->formats()->time($value, DateFormatter::style($style));
    }

    public function formatDateTime(?DateTimeInterface $value, string $dateStyle = 'medium', string $timeStyle = 'short'): string
    {
        return $value === null ? '' : $this->formats()->dateTime($value, DateFormatter::style($dateStyle), DateFormatter::style($timeStyle));
    }

    public function formatNumber(int|float|null $value, ?int $fractionDigits = null): string
    {
        return $value === null ? '' : $this->formats()->number($value, $fractionDigits);
    }

    public function formatPercent(int|float|null $ratio, int $fractionDigits = 0): string
    {
        return $ratio === null ? '' : $this->formats()->percent((float) $ratio, $fractionDigits);
    }

    public function formatFileSize(?int $bytes): string
    {
        return $bytes === null ? '' : $this->formats()->fileSize($bytes);
    }

    public function formatMoney(?Money $money): string
    {
        return $money === null ? '' : $this->money->format($money);
    }

    /**
     * @param string $width wide, abbreviated or narrow
     */
    public function monthName(int $month, string $width = 'wide', bool $standAlone = true): string
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException(sprintf('Month %d is not valid: use 1 for January … 12 for December.', $month));
        }

        $width = self::width($width);

        return $this->formats()->monthName($month, $width, $standAlone);
    }

    /**
     * @param string $width wide, abbreviated or narrow
     */
    public function weekdayName(int $isoDay, string $width = 'wide', bool $standAlone = true): string
    {
        if ($isoDay < 1 || $isoDay > 7) {
            throw new InvalidArgumentException(sprintf('Weekday %d is not valid: use 1 for Monday … 7 for Sunday.', $isoDay));
        }

        $width = self::width($width);

        return $this->formats()->weekdayName($isoDay, $width, $standAlone);
    }

    private static function width(string $width): NameWidth
    {
        return NameWidth::tryFrom($width) ?? throw new InvalidArgumentException(sprintf('Name width "%s" is not valid: use wide, abbreviated or narrow.', $width));
    }

    private function formats(): IntlLocaleFormats
    {
        return $this->dates->formats($this->viewer());
    }

    private function viewer(): Viewer
    {
        return Viewer::fromRequest($this->request->get(), $this->defaultViewer);
    }
}
