<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Consent;

use SightPress\Core\Infrastructure\Privacy\ConsentRecords;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Module\Event\AccountChanged;
use SightPress\Module\Privacy\ConsentManager;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * What someone agreed to, for *My account → Your data*, and withdrawing it there (GD-7).
 */
final readonly class YourConsents
{
    public function __construct(
        private ConsentManager $consent,
        private ConsentRecords $records,
        private PrivacyText $text,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * The newest consent for each purpose. A purpose whose feature is off now keeps its key as a name.
     *
     * @return list<array{purpose: string, label: string, description: string|null, version: string, given: \DateTimeImmutable, withdrawn: \DateTimeImmutable|null}>
     */
    public function of(int $userId, string $locale): array
    {
        $purposes = [];
        foreach ($this->consent->purposes() as $purpose) {
            $purposes[$purpose->key] = $purpose;
        }
        $consents = [];
        foreach ($this->records->of($userId) as $entry) {
            $purpose = $purposes[$entry->purpose] ?? null;
            $consents[$entry->purpose] ??= [
                'purpose' => $entry->purpose,
                'label' => $purpose === null ? $entry->purpose : $this->text->translate($purpose->label, $locale),
                'description' => $purpose === null ? null : $this->text->translate($purpose->description, $locale),
                'version' => $entry->textVersion,
                'given' => $entry->givenAt,
                'withdrawn' => $entry->withdrawnAt,
            ];
        }

        return array_values($consents);
    }

    /**
     * @return bool whether consent stood until now
     */
    public function withdraw(int $userId, string $purpose): bool
    {
        if (!$this->consent->hasConsented($userId, $purpose)) {
            return false;
        }
        $this->consent->withdraw($userId, $purpose);
        $this->events->dispatch(new AccountChanged($userId, $userId, ['consent']));

        return true;
    }
}
