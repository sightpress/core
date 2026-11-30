<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use SightPress\Module\Privacy\ErasureResult;
use SightPress\Module\Privacy\ErasureRule;
use SightPress\Module\Privacy\LawfulBasis;
use SightPress\Module\Privacy\PersonalDataCategory;
use SightPress\Module\Privacy\PersonalDataProvider;
use SightPress\Module\Privacy\PersonalDataSet;
use SightPress\Module\Privacy\Retention;
use SightPress\Module\Privacy\UserRef;
use SightPress\Module\Text\Message;

/**
 * The list of erased accounts (`erasure_log`, GD-4). Someone with an account isn't in it, so there is nothing to export.
 */
final readonly class ErasureLogData implements PersonalDataProvider
{
    public const string KEY = 'privacy.erasures';

    public function describe(): PersonalDataSet
    {
        return new PersonalDataSet(
            self::KEY,
            new Message('Accounts that were deleted'),
            new Message('To delete an account again if an older backup of the site is restored.'),
            [PersonalDataCategory::Account],
            LawfulBasis::LegalObligation,
            Retention::whileAccountExists(),
            ErasureRule::Keep,
            new Message('Only the account’s number and a scrambled form of its email address, which nobody can read back, and only once the account is deleted. It is kept after that.'),
        );
    }

    public function export(UserRef $user): iterable
    {
        return [];
    }

    public function erase(UserRef $user): ErasureResult
    {
        return ErasureResult::nothing();
    }
}
