<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Clock\ClockInterface;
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
 * Requests for a person's data and to erase it (`privacy_request`, GD-3, GD-4), with the downloads they made.
 */
final readonly class RequestData implements PersonalDataProvider
{
    public const string KEY = 'privacy.requests';

    public function __construct(
        private PrivacyRequests $requests,
        private FilesystemOperator $storage,
        private ClockInterface $clock,
    ) {
    }

    public function describe(): PersonalDataSet
    {
        return new PersonalDataSet(
            self::KEY,
            new Message('Your requests about your data'),
            new Message('To prepare the downloads of your data you ask for, and to delete your account when you ask.'),
            [PersonalDataCategory::Account],
            LawfulBasis::LegalObligation,
            Retention::days(7),
            notes: new Message('A download is deleted 7 days after it is ready.'),
        );
    }

    public function export(UserRef $user): iterable
    {
        return array_map(static fn (PrivacyRequest $request): array => [
            'kind' => $request->kind,
            'status' => $request->status,
            'asked_at' => ExportedDate::of($request->requestedAt),
            'finished_at' => ExportedDate::of($request->finishedAt),
        ], $this->requests->ofUser($user->userId));
    }

    public function erase(UserRef $user): ErasureResult
    {
        $deleted = 0;
        $files = 0;
        foreach ($this->requests->ofUser($user->userId) as $request) {
            if ($request->kind === PrivacyRequest::ERASURE) {
                // The erasure itself: it records that it happened, and points at the tombstone.
                continue;
            }
            if ($request->filePath !== null) {
                try {
                    $this->storage->delete($request->filePath);
                    ++$files;
                } catch (FilesystemException) {
                    // The file holds everything about the person, so the row that names it stays and the download ends
                    // now: nobody can open it, and every `schedule:run` tries to delete it until it is gone.
                    $this->requests->expireNow($request->id, $this->clock->now());
                    continue;
                }
            }
            $this->requests->delete($request->id);
            ++$deleted;
        }

        return new ErasureResult(deleted: $deleted, files: $files);
    }
}
