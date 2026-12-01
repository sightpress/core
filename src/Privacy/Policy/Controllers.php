<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tenant\OwnerType;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Event\SettingsChanged;

/**
 * Reads and changes who is responsible for the personal data: the owner's details come from *Site settings*, the
 * country, the data protection officer and the representatives (Art. 27) from *Settings → Privacy*.
 */
final readonly class Controllers
{
    public const string COUNTRY = 'privacy.country';

    public const string DPO = 'privacy.dpo';

    public const string REPRESENTATIVE_UK = 'privacy.representative_uk';

    public const string REPRESENTATIVE_EU = 'privacy.representative_eu';

    /** In the country setting: none of the listed countries. */
    public const string ELSEWHERE = 'other';

    public function __construct(
        private SiteSettings $settings,
        private Site $site,
        private EventDispatcherInterface $events,
    ) {
    }

    public function current(): Controller
    {
        $profile = SiteProfile::read($this->settings);
        $person = $this->site->ownerType === OwnerType::Person;
        $country = $this->text(self::COUNTRY) ?? SupervisoryAuthority::guess($this->site->defaultTimezone);

        return new Controller(
            $profile->legalName ?? ($person ? $this->firstOwner() : null) ?? $this->site->name,
            $person,
            $profile->email,
            $profile->phone,
            $profile->address,
            $country === self::ELSEWHERE ? null : $country,
            $this->text(self::DPO),
            $this->text(self::REPRESENTATIVE_UK),
            $this->text(self::REPRESENTATIVE_EU),
        );
    }

    /**
     * @param array<string, string> $values setting key => what it is now
     *
     * @return list<string> the keys that changed
     */
    public function change(array $values, ?int $actorId): array
    {
        $changed = [];
        foreach ($values as $key => $value) {
            if (trim($value) !== ($this->text($key) ?? '')) {
                $this->settings->set($key, trim($value));
                $changed[] = $key;
            }
        }
        if ($changed !== []) {
            $this->events->dispatch(new SettingsChanged($changed, $actorId));
        }

        return $changed;
    }

    /**
     * The name a person's site was made with.
     */
    private function firstOwner(): ?string
    {
        $starter = json_decode($this->settings->get(StarterContent::SETTING) ?? '', true);
        $owner = is_array($starter) ? $starter['owner'] ?? null : null;

        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    private function text(string $key): ?string
    {
        $value = trim((string) $this->settings->get($key));

        return $value === '' ? null : $value;
    }
}
