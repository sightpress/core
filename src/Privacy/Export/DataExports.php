<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Export;

use DateTimeImmutable;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use SightPress\Core\Privacy\Contract\PersonRefs;
use SightPress\Core\Privacy\PrivacyRequest;
use SightPress\Core\Privacy\PrivacyRequests;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\AccountPreferences;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Event\UserDataExported;
use Throwable;

/**
 * *Download your data* (GD-3): a person (or someone who manages people, for another account) asks; `schedule:run`
 * builds the ZIP on its next run ({@see runDue()}), stores it privately in the site's storage and emails whoever asked
 * that it is ready, without a link. Only whoever asked can download it, for {@see KEEP}; then it is deleted. One at a
 * time: asking again while one is waiting or ready gives the same one.
 */
final readonly class DataExports
{
    public const string KEEP = '+7 days';

    public const string DIRECTORY = 'privacy/exports/';

    public function __construct(
        private PrivacyRequests $requests,
        private ExportBuilder $builder,
        private PersonRefs $people,
        private FilesystemOperator $storage,
        private AuditTrail $audit,
        private EventDispatcherInterface $events,
        private ExportReadyMail $mail,
        private ServerRequestFactoryInterface $serverRequests,
        private AccountPreferences $preferences,
        private Site $site,
    ) {
    }

    public function request(int $userId, int $requestedBy, DateTimeImmutable $now): PrivacyRequest
    {
        $open = $this->current($userId, $requestedBy, $now);
        if ($open !== null) {
            return $open;
        }
        $request = $this->requests->add(PrivacyRequest::EXPORT, $userId, $requestedBy, $now);
        $this->audit->record(new AuditRecord(
            'privacy.export_requested',
            $userId === $requestedBy ? 'Asked for a download of their own data.' : 'Asked for a download of the data of another account.',
            $requestedBy,
            'user',
            $userId,
        ));

        return $request;
    }

    /**
     * The export of the person that `$requestedBy` asked for and can still use (waiting, being built or ready).
     */
    public function current(int $userId, int $requestedBy, DateTimeImmutable $now): ?PrivacyRequest
    {
        $latest = $this->requests->latest(PrivacyRequest::EXPORT, $userId, $requestedBy);

        return $latest !== null && $latest->isOpen($now) ? $latest : null;
    }

    /**
     * The newest export `$requestedBy` asked for about the person, whatever its state (to say it failed or expired).
     */
    public function latest(int $userId, int $requestedBy): ?PrivacyRequest
    {
        return $this->requests->latest(PrivacyRequest::EXPORT, $userId, $requestedBy);
    }

    /**
     * Builds the waiting exports and deletes the expired ones. For `schedule:run`.
     *
     * @return array{built: int, failed: int, deleted: int}
     */
    public function runDue(DateTimeImmutable $now): array
    {
        $counts = ['built' => 0, 'failed' => 0, 'deleted' => 0];
        while (($request = $this->requests->claim(PrivacyRequest::EXPORT, $now)) !== null) {
            ++$counts[$this->finish($request, $now) ? 'built' : 'failed'];
        }
        foreach ($this->requests->expiredExports($now) as $expired) {
            $counts['deleted'] += $this->deleteFile($expired) ? 1 : 0;
        }

        return $counts;
    }

    /**
     * The ZIP of a person's data at once, for `site:user:export`. Audited with the command line as the actor.
     */
    public function buildNow(int $userId, DateTimeImmutable $now): ?string
    {
        $user = $this->people->of($userId);
        if ($user === null) {
            return null;
        }
        $zip = $this->builder->build($user, $this->requestFor(null), $now);
        $this->audit->record(new AuditRecord('privacy.exported', 'Wrote a download of the data of an account from the command line.', null, 'user', $userId));
        $this->events->dispatch(new UserDataExported($userId, null));

        return $zip;
    }

    /**
     * The ZIP for whoever asked for it, or null (not theirs, not ready, expired or gone).
     */
    public function download(int $id, int $actorId, DateTimeImmutable $now): ?string
    {
        $request = $this->requests->find($id);
        if ($request === null || $request->kind !== PrivacyRequest::EXPORT || $request->requestedBy !== $actorId || !$request->isReady($now) || $request->filePath === null) {
            return null;
        }
        try {
            $zip = $this->storage->read($request->filePath);
        } catch (FilesystemException) {
            return null;
        }
        $this->audit->record(new AuditRecord('privacy.export_downloaded', 'Downloaded a copy of an account’s data.', $actorId, 'user', $request->userId));

        return $zip;
    }

    private function finish(PrivacyRequest $request, DateTimeImmutable $now): bool
    {
        $user = $this->people->of($request->userId);
        if ($user === null) {
            $this->requests->finish($request->id, PrivacyRequest::FAILED, $now);

            return false;
        }
        $path = self::DIRECTORY . bin2hex(random_bytes(16)) . '.zip';
        try {
            $this->storage->write($path, $this->builder->build($user, $this->requestFor($request->requestedBy), $now));
        } catch (Throwable) {
            // Nothing about the person goes to the log; they can ask again.
            $this->requests->finish($request->id, PrivacyRequest::FAILED, $now);

            return false;
        }
        $this->requests->finish($request->id, PrivacyRequest::READY, $now, $path, $now->modify(self::KEEP));
        $this->audit->record(new AuditRecord('privacy.exported', 'A download of an account’s data is ready.', null, 'user', $request->userId));
        $this->events->dispatch(new UserDataExported($request->userId, $request->requestedBy));
        if ($request->requestedBy !== null) {
            $this->mail->send($request->requestedBy, $request->userId === $request->requestedBy);
        }

        return true;
    }

    private function deleteFile(PrivacyRequest $request): bool
    {
        try {
            if ($request->filePath !== null) {
                $this->storage->delete($request->filePath);
            }
        } catch (FilesystemException) {
            // Tried again on the next run: the row still names the file until it is gone.
            return false;
        }
        $this->requests->forgetFile($request->id);

        return true;
    }

    /**
     * A request in the language of whoever asked (the site's own for the command line), for the page in the ZIP.
     */
    private function requestFor(?int $userId): \Psr\Http\Message\ServerRequestInterface
    {
        $viewer = Viewer::recipient($userId === null ? null : $this->preferences->preferencesOf($userId), $this->site);

        return $this->serverRequests->createServerRequest('GET', 'https://' . ($this->site->domains[0] ?? 'localhost') . '/')->withAttribute(Viewer::class, $viewer);
    }
}
