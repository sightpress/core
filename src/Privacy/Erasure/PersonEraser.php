<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\Contract\PersonRefs;
use SightPress\Core\User\Contract\AccountRoster;
use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;
use SightPress\Module\Event\UserErased;

/**
 * Erases one person (GD-4, ADR-0084): every data set of every module, also of those
 * turned off on the site because their data is still there, in one transaction, so nobody is left
 * half erased; a run that fails can be made again. The audit log goes next to last, because it reads the names from the
 * account, and the account last: it becomes the *Former user* tombstone.
 */
final readonly class PersonEraser
{
    /** Erased after everything else, in this order. */
    private const array LAST = ['audit.log', 'user.account'];

    public function __construct(
        private Connection $connection,
        private PersonalDataInventory $inventory,
        private PersonRefs $people,
        private ErasureLog $log,
        private AccountRoster $accounts,
        private AuditTrail $audit,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @return bool false when there is no such account
     */
    public function erase(int $userId, ?int $requestedBy, DateTimeImmutable $now): bool
    {
        $user = $this->people->of($userId);
        if ($user === null) {
            return false;
        }
        $providers = $this->inventory->everyProvider();
        $last = [];
        foreach (self::LAST as $key) {
            if (isset($providers[$key])) {
                $last[$key] = $providers[$key];
                unset($providers[$key]);
            }
        }
        $this->connection->transactional(function () use ($providers, $last, $user, $requestedBy, $now): void {
            $details = [];
            foreach ([...$providers, ...$last] as $key => $provider) {
                $result = $provider->erase($user);
                $details[$key] = $result->deleted + $result->pseudonymised + $result->files;
            }
            $this->log->add($user->userId, $user->email, $now);
            $this->audit->record(new AuditRecord('privacy.erased', 'Erased an account. What it wrote stays under “Former user”.', $requestedBy === $user->userId ? null : $requestedBy, 'user', $user->userId, array_filter($details, static fn (int $count): bool => $count > 0)));
        });
        $this->accounts->reload($userId);
        $this->log->writeFile();
        $this->events->dispatch(new UserErased($userId, $requestedBy));

        return true;
    }
}
