<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Placeholder;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SightPress\Core\Block\Contract\PlaceholderPage;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\AccountNames;
use SightPress\Module\Placeholder\PlaceholderType;

/**
 * Core's own details: the site's, from its settings; the page's; the year; and the names of the person reading, which
 * are personal. They are read when they are filled in, so a change of the settings shows on every page.
 */
final readonly class CoreDetails
{
    public function __construct(
        private Site $site,
        private SiteSettings $settings,
        private AccountNames $accounts,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<Detail>
     */
    public function all(): array
    {
        return [
            new Detail('site.name', new Message('Name of the site'), new Message('The site’s name, from the site settings.')),
            new Detail('site.legal_name', new Message('Full legal name'), new Message('The full legal name of who runs the site, from the site settings.')),
            new Detail('site.description', new Message('About the site'), new Message('The short description of the site, from the site settings.')),
            new Detail('site.email', new Message('Contact email address'), new Message('The contact email address, from the site settings.'), PlaceholderType::Email),
            new Detail('site.phone', new Message('Contact phone number'), new Message('The contact phone number, from the site settings.'), PlaceholderType::Phone),
            new Detail('site.address', new Message('Postal address'), new Message('The postal address, from the site settings.')),
            new Detail('site.url', new Message('Address of the site'), new Message('The web address of the site’s home page.'), PlaceholderType::Url),
            new Detail('year', new Message('This year'), new Message('The year it is when the page is read, for example for a copyright notice.')),
            new Detail('page.title', new Message('Title of this page'), new Message('The title of the page the text is on.')),
            new Detail('page.updated', new Message('When this page changed'), new Message('The day the page last changed.'), PlaceholderType::Date),
            new Detail('user.first_name', new Message('First name of the reader'), new Message('The first name of the person reading. Only on pages for members only.'), personal: true),
            new Detail('user.display_name', new Message('Name of the reader'), new Message('The name the person reading shows to others. Only on pages for members only.'), personal: true),
        ];
    }

    public function value(string $name, PlaceholderPage $page): string|DateTimeImmutable|null
    {
        $profile = SiteProfile::read($this->settings);

        return match ($name) {
            'site.name' => $this->settings->get(SiteProfile::NAME) ?? $this->site->name,
            'site.legal_name' => $profile->legalName,
            'site.description' => $profile->description,
            'site.email' => $profile->email,
            'site.phone' => $profile->phone,
            'site.address' => $profile->address,
            'site.url' => 'https://' . ($this->site->domains[0] ?? 'localhost'),
            'year' => $this->clock->now()->setTimezone(new \DateTimeZone($this->site->defaultTimezone))->format('Y'),
            'page.title' => $page->title,
            'page.updated' => $page->updatedAt,
            default => $this->name($name, $page),
        };
    }

    private function name(string $name, PlaceholderPage $page): ?string
    {
        $names = $page->viewerId === null ? null : $this->accounts->namesOf($page->viewerId);

        return $name === 'user.first_name' ? $names['first'] ?? null : $names['display'] ?? null;
    }
}
