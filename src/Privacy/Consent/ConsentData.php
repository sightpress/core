<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Consent;

use SightPress\Core\Infrastructure\Privacy\ConsentEntry;
use SightPress\Core\Infrastructure\Privacy\ConsentRecords;
use SightPress\Core\Infrastructure\Privacy\ExportedDate;
use SightPress\Module\Privacy\ErasureResult;
use SightPress\Module\Privacy\LawfulBasis;
use SightPress\Module\Privacy\PersonalDataCategory;
use SightPress\Module\Privacy\PersonalDataProvider;
use SightPress\Module\Privacy\PersonalDataSet;
use SightPress\Module\Privacy\Retention;
use SightPress\Module\Privacy\UserRef;
use SightPress\Module\Text\Message;

/**
 * What the person agreed to on the site (`consent_record`, GD-7).
 */
final readonly class ConsentData implements PersonalDataProvider
{
    public const string KEY = 'privacy.consent';

    public function __construct(private ConsentRecords $records)
    {
    }

    public function describe(): PersonalDataSet
    {
        return new PersonalDataSet(
            self::KEY,
            new Message('What you agreed to'),
            new Message('To prove what you agreed to and when, and to stop when you change your mind.'),
            [PersonalDataCategory::Consent],
            LawfulBasis::LegalObligation,
            Retention::whileAccountExists(),
        );
    }

    public function export(UserRef $user): iterable
    {
        return array_map(static fn (ConsentEntry $entry): array => [
            'purpose' => $entry->purpose,
            'text_version' => $entry->textVersion,
            'agreed_at' => ExportedDate::of($entry->givenAt),
            'withdrawn_at' => ExportedDate::of($entry->withdrawnAt),
        ], $this->records->of($user->userId));
    }

    public function erase(UserRef $user): ErasureResult
    {
        return new ErasureResult(deleted: $this->records->forget($user->userId));
    }
}
