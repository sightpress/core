<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Message;
use SightPress\Module\Event\SettingsChanged;
use SightPress\Module\Privacy\LawfulBasis;
use SightPress\Module\Privacy\PersonalDataSet;

/**
 * The lawful basis of each data set: what the module suggests until the owner decides (stage-5 gap 4).
 */
final readonly class LawfulBases
{
    public const string PREFIX = 'privacy.basis.';

    public function __construct(
        private SiteSettings $settings,
        private EventDispatcherInterface $events,
    ) {
    }

    public function of(PersonalDataSet $set): LawfulBasis
    {
        return $this->chosen($set) ?? $set->lawfulBasis;
    }

    /**
     * What the owner decided, or null while it is only suggested.
     */
    public function chosen(PersonalDataSet $set): ?LawfulBasis
    {
        return LawfulBasis::tryFrom($this->settings->get(self::PREFIX . $set->key) ?? '');
    }

    /**
     * @param array<string, string> $bases data set key => a basis, or '' for the suggested one
     *
     * @return list<string> the setting keys that changed
     */
    public function change(array $bases, ?int $actorId): array
    {
        $changed = [];
        foreach ($bases as $key => $basis) {
            if ($basis !== ($this->settings->get(self::PREFIX . $key) ?? '')) {
                $this->settings->set(self::PREFIX . $key, $basis);
                $changed[] = self::PREFIX . $key;
            }
        }
        if ($changed !== []) {
            $this->events->dispatch(new SettingsChanged($changed, $actorId));
        }

        return $changed;
    }

    public static function label(LawfulBasis $basis): Message
    {
        return match ($basis) {
            LawfulBasis::Consent => new Message('consent'),
            LawfulBasis::Contract => new Message('needed for what the person asked for, such as an account (contract)'),
            LawfulBasis::LegalObligation => new Message('a legal duty'),
            LawfulBasis::VitalInterests => new Message('protecting someone’s life'),
            LawfulBasis::PublicTask => new Message('a task in the public interest'),
            LawfulBasis::LegitimateInterests => new Message('legitimate interests, such as the site’s security'),
        };
    }
}
