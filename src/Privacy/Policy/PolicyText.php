<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use IntlDateFormatter;
use Locale;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use SightPress\Core\Page\Contract\StarterPolicy;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Privacy\PersonalDataSet;
use SightPress\Module\Privacy\ProcessorDeclaration;

/**
 * The Privacy Policy as text (GD-5), in any of the site's languages, from what the site keeps now ({@see PolicyFacts}).
 * The words are in the interface catalogues; what modules declare is in their own.
 */
final readonly class PolicyText implements StarterPolicy
{
    public function __construct(
        private PolicyFacts $facts,
        private LawfulBases $bases,
        private PolicyReview $review,
        private PrivacyText $text,
        private TemplateRenderer $templates,
        private ServerRequestFactoryInterface $requests,
        private ClockInterface $clock,
        private Site $site,
    ) {
    }

    public function html(string $locale, string $contact): string
    {
        $controller = $this->facts->controller();
        $language = $locale === '' ? $this->site->defaultLocale : $locale;
        $request = $this->requests->createServerRequest('GET', 'https://' . ($this->site->domains[0] ?? 'localhost') . '/')
            ->withAttribute(Viewer::class, new Viewer($language, $this->site->defaultTimezone));

        return trim($this->templates->render($request, '@privacy/policy.html.twig', [
            'site_name' => $this->site->name,
            'controller' => $controller,
            'country' => $controller->country === null ? null : self::country($controller->country, $locale),
            'authority' => SupervisoryAuthority::of($controller->country, $locale),
            'german' => $controller->country === 'DE',
            'date' => (string) new IntlDateFormatter(str_replace('-', '_', $locale), IntlDateFormatter::LONG, IntlDateFormatter::NONE, $this->site->defaultTimezone)->format($this->clock->now()),
            'contact' => $contact,
            'sets' => array_values(array_map(fn (PersonalDataSet $set): array => [
                'label' => $this->text->translate($set->label, $locale),
                'purpose' => $this->text->translate($set->purpose, $locale),
                'basis' => LawfulBases::label($this->bases->of($set)),
                'retention' => $this->facts->retentionOf($set),
                'notes' => $set->notes === null ? null : $this->text->translate($set->notes, $locale),
            ], $this->facts->dataSets())),
            'not_stored' => $this->facts->notStored(),
            'processors' => array_values(array_map(fn (ProcessorDeclaration $processor): array => [
                'name' => $processor->name,
                'sent' => $this->text->translate($processor->dataSent, $locale),
                'countries' => self::countries($processor, $locale),
                'elsewhere' => in_array('ZZ', $processor->countries, true),
                'transfer' => array_any($processor->countries, SupervisoryAuthority::isTransfer(...)),
                'safeguards' => $processor->safeguards === null ? null : $this->text->translate($processor->safeguards, $locale),
                'url' => $processor->privacyPolicyUrl,
            ], $this->facts->processors())),
            'cookies' => array_map(fn (array $cookie): array => ['purpose' => $this->text->translate($cookie['purpose'], $locale)] + $cookie, $this->facts->cookies()),
        ]));
    }

    public function written(): void
    {
        $this->review->accept();
    }

    /**
     * The countries a third party names, in the language. ZZ ("and others", or "not stated") isn't one.
     */
    public static function countries(ProcessorDeclaration $processor, string $locale): string
    {
        return implode(', ', array_map(static fn (string $code): string => self::country($code, $locale), array_values(array_diff($processor->countries, ['ZZ']))));
    }

    public static function country(string $code, string $locale): string
    {
        return (string) Locale::getDisplayRegion('-' . $code, str_replace('-', '_', $locale));
    }
}
