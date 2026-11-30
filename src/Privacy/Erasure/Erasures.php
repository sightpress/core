<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use DateTimeImmutable;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SightPress\Core\Privacy\Contract\PersonRefs;
use SightPress\Core\Privacy\PrivacyRequest;
use SightPress\Core\Privacy\PrivacyRequests;
use SightPress\Core\Rbac\Contract\PermissionHolders;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\User\Contract\Account;
use SightPress\Core\User\Contract\AccountDirectory;
use SightPress\Core\User\Contract\AccountRoster;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Event\UserErasureCancelled;
use SightPress\Module\Event\UserErasureScheduled;
use Throwable;

/**
 * *Delete your account* (GD-4, D44): the account is deactivated and signed out everywhere at once and erased after the
 * tenant's grace period by `schedule:run`. Signing in before then cancels it, unless an admin had already deactivated
 * the account; so does reactivating it. An account nobody can sign in to yet is erased on the next run. The only admin
 * who can sign in is never erased.
 */
final readonly class Erasures
{
    /** Who holds this can run the site: one of them must always be able to sign in. */
    public const string ADMIN = 'settings.manage';

    /** When an erasure that failed is tried again. */
    public const string RETRY = '+1 hour';

    public function __construct(
        private PrivacyRequests $requests,
        private PersonEraser $eraser,
        private PersonRefs $people,
        private Accounts $accounts,
        private AccountDirectory $directory,
        private AccountRoster $roster,
        private PermissionHolders $holders,
        private SignedInDevices $devices,
        private ErasureMail $mail,
        private AuditTrail $audit,
        private EventDispatcherInterface $events,
        private TenantConfig $config,
        private LoggerInterface $logger,
    ) {
    }

    public function graceDays(): int
    {
        return $this->config->erasureGraceDays;
    }

    /**
     * The account's erasure that hasn't happened yet, or null.
     */
    public function waiting(int $userId): ?PrivacyRequest
    {
        foreach ($this->requests->ofUser($userId) as $request) {
            if ($request->kind === PrivacyRequest::ERASURE && in_array($request->status, [PrivacyRequest::PENDING, PrivacyRequest::WORKING], true)) {
                return $request;
            }
        }

        return null;
    }

    /**
     * @param int|null $requestedBy the account itself, or an admin; null for the command line
     *
     * @throws ErasureRefused
     */
    public function schedule(int $userId, ?int $requestedBy, DateTimeImmutable $now): ?PrivacyRequest
    {
        $account = $this->account($userId);
        if ($account === null) {
            return null;
        }
        $waiting = $this->waiting($userId);
        if ($waiting !== null) {
            return $waiting;
        }
        $this->guard($userId);
        $active = $account->isActive();
        $locked = $account->isPending() || $account->awaitsEmailVerification();
        $due = $locked ? $now : $now->modify(sprintf('+%d days', $this->graceDays()));
        $request = $this->requests->add(PrivacyRequest::ERASURE, $userId, $requestedBy, $now, $due, $active);
        if ($active) {
            $this->roster->deactivate($userId, $requestedBy);
        }
        $user = $this->people->of($userId);
        if ($user !== null) {
            $this->devices->signOut($user);
        }
        $this->audit->record(new AuditRecord('privacy.erasure_requested', $userId === $requestedBy ? 'Asked for their own account to be deleted.' : 'Asked for an account to be deleted.', $requestedBy, 'user', $userId, ['erases_at' => $due->format(DATE_ATOM)]));
        $this->events->dispatch(new UserErasureScheduled($userId, $requestedBy, $due));
        if ($active) {
            $this->mail->scheduled($account, $due);
        }

        return $request;
    }

    /**
     * @throws ErasureRefused
     */
    public function eraseNow(int $userId, ?int $requestedBy, DateTimeImmutable $now): bool
    {
        $account = $this->account($userId);
        if ($account === null) {
            return false;
        }
        $this->guard($userId);
        // Claimed first, so a run of `schedule:run` at this moment doesn't erase it too.
        $waiting = $this->waiting($userId);
        $request = $waiting !== null ? $waiting : $this->requests->add(PrivacyRequest::ERASURE, $userId, $requestedBy, $now, $now, $account->isActive());
        if (!$this->requests->start($request->id, $now)) {
            return false;
        }

        return $this->perform($request, $requestedBy, $now);
    }

    /**
     * Stops a waiting erasure. The account can sign in again if it could before.
     *
     * @return bool whether there was one to stop
     */
    public function cancel(int $userId, ?int $cancelledBy, DateTimeImmutable $now, bool $reactivate = true): bool
    {
        $waiting = $this->waiting($userId);
        if ($waiting === null || !$this->requests->cancel($waiting->id, $now)) {
            return false;
        }
        $this->audit->record(new AuditRecord('privacy.erasure_cancelled', 'Cancelled the deletion of an account.', $cancelledBy, 'user', $userId));
        if ($reactivate && $waiting->wasActive) {
            $this->roster->reactivate($userId, $cancelledBy);
        }
        $this->events->dispatch(new UserErasureCancelled($userId, $cancelledBy));

        return true;
    }

    /**
     * Erases the accounts whose grace period has ended. For `schedule:run`.
     *
     * @return array{erased: int, failed: int, cancelled: int}
     */
    public function runDue(DateTimeImmutable $now): array
    {
        $counts = ['erased' => 0, 'failed' => 0, 'cancelled' => 0];
        while (($request = $this->requests->claim(PrivacyRequest::ERASURE, $now)) !== null) {
            $account = $this->account($request->userId);
            if ($account?->isActive() === true) {
                // It can sign in again, so nobody wants it gone.
                $this->requests->finish($request->id, PrivacyRequest::CANCELLED, $now);
                $this->events->dispatch(new UserErasureCancelled($request->userId, null));
                ++$counts['cancelled'];
                continue;
            }
            try {
                $this->guard($request->userId);
            } catch (ErasureRefused) {
                $this->requests->finish($request->id, PrivacyRequest::FAILED, $now);
                $this->audit->record(new AuditRecord('privacy.erasure_refused', 'Didn’t delete an account: no other admin can sign in.', null, 'user', $request->userId));
                if ($request->wasActive) {
                    $this->roster->reactivate($request->userId, null);
                }
                ++$counts['failed'];
                continue;
            }
            ++$counts[$this->perform($request, $request->requestedBy, $now) ? 'erased' : 'failed'];
        }

        return $counts;
    }

    /**
     * Erases an account again after a backup from before its erasure was restored ({@see ReapplyErasures}).
     *
     * @throws ErasureRefused
     */
    public function reapply(int $userId, DateTimeImmutable $now): bool
    {
        $this->guard($userId);

        return $this->eraser->erase($userId, null, $now);
    }

    private function perform(PrivacyRequest $request, ?int $requestedBy, DateTimeImmutable $now): bool
    {
        $account = $this->accounts->findAccount($request->userId);
        $email = $account?->email();
        $viewer = $account === null ? null : $this->mail->viewer($account);
        try {
            $erased = $account !== null && !$account->isFormerUser() && $this->eraser->erase($request->userId, $requestedBy, $now);
        } catch (Throwable $exception) {
            // Nothing was erased: it is tried again later. What failed could name the person, so only its kind is logged.
            $this->logger->error('Erasing account {id} failed and is tried again in an hour ({kind}).', ['id' => $request->userId, 'kind' => $exception::class]);
            $this->requests->postpone($request->id, $now->modify(self::RETRY));

            return false;
        }
        $this->requests->finish($request->id, PrivacyRequest::DONE, $now);
        if ($erased && $email !== null && $viewer !== null) {
            $this->mail->erased($email, $viewer);
        }

        return true;
    }

    private function account(int $userId): ?Account
    {
        $account = $this->accounts->findAccount($userId);

        return $account === null || $account->isFormerUser() ? null : $account;
    }

    /**
     * @throws ErasureRefused
     */
    private function guard(int $userId): void
    {
        $admins = $this->holders->userIdsWith(self::ADMIN);
        if (!in_array($userId, $admins, true)) {
            return;
        }
        $others = $this->directory->findAccounts(array_values(array_diff($admins, [$userId])));
        if (!array_any($others, static fn (Account $account): bool => $account->isActive())) {
            throw ErasureRefused::lastAdmin();
        }
    }
}
