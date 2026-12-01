<?php

declare(strict_types=1);

namespace SightPress\Core\User;

use SightPress\Core\Template\Message;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SightPress\Core\Infrastructure\Clock\SystemClock;
use SightPress\Core\Infrastructure\Privacy\ConsentRecords;
use SightPress\Core\Infrastructure\Sms\TextConsent;
use SightPress\Core\User\Contract\AccountException;
use SightPress\Core\User\Contract\AccountPhone;
use SightPress\Core\User\Contract\AccountPhones;
use SightPress\Core\User\Contract\Account;
use SightPress\Core\Template\ViewerPreferences;
use SightPress\Core\User\Contract\AccountDirectory;
use SightPress\Core\User\Contract\AccountNames;
use SightPress\Core\User\Contract\AccountPreferences;
use SightPress\Core\User\Contract\Accounts;
use SightPress\Core\User\Entity\User;

/**
 * The site's users, in the site's own database.
 */
final readonly class UserRepository implements Accounts, AccountDirectory, AccountPreferences, AccountPhones, AccountNames
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock = new SystemClock(),
    ) {
    }

    public function phoneOf(int $accountId): ?AccountPhone
    {
        $user = $this->find($accountId);
        if ($user === null) {
            return null;
        }
        return new AccountPhone($user->phone(), $user->phoneVerifiedAt(), $user->wantsTexts(), $user->smsNotifications(), $user->smsOptOutAt());
    }

    public function accountWithPhone(string $e164): ?int
    {
        return $this->findByPhone($e164)?->id();
    }

    public function findByPhone(string $e164): ?User
    {
        return $e164 === '' ? null : $this->entityManager->getRepository(User::class)->findOneBy(['phoneE164' => $e164]);
    }

    public function confirmPhone(int $accountId, string $e164, ?string $lookup): void
    {
        $user = $this->find($accountId);
        $holder = $this->findByPhone($e164);
        if ($user === null || ($holder !== null && $holder !== $user)) {
            throw new AccountException('Another account already uses this number.');
        }
        $user->confirmPhone($e164, $lookup, $this->clock->now());
        $this->entityManager->flush();
    }

    public function removePhone(int $accountId): bool
    {
        $user = $this->find($accountId);
        if ($user === null || $user->phone() === null) {
            return false;
        }
        $this->entityManager->wrapInTransaction(function () use ($user, $accountId): void {
            $user->removePhone($this->clock->now());
            $this->entityManager->flush();
            $this->consents()->withdraw($accountId, TextConsent::PURPOSE);
        });

        return true;
    }

    public function chooseTexts(int $accountId, bool $wanted, array $notifications): void
    {
        $user = $this->find($accountId);
        if ($user === null) {
            return;
        }
        $this->entityManager->wrapInTransaction(function () use ($user, $accountId, $wanted, $notifications): void {
            $user->chooseTexts($wanted, $notifications, $this->clock->now());
            $this->entityManager->flush();
            if ($wanted) {
                $this->consents()->give($accountId, TextConsent::PURPOSE, TextConsent::VERSION);
            } else {
                $this->consents()->withdraw($accountId, TextConsent::PURPOSE);
            }
        });
    }

    /**
     * Changes the account's own copy after its consent to text messages was given or withdrawn elsewhere (GD-7). The
     * notifications it chose stay.
     */
    public function followTextConsent(int $accountId, bool $given): void
    {
        $user = $this->find($accountId);
        if ($user !== null) {
            $user->chooseTexts($given, $user->smsNotifications(), $this->clock->now());
            $this->entityManager->flush();
        }
    }

    public function textReply(string $e164, bool $stopped): ?int
    {
        $user = $this->findByPhone($e164);
        if ($user === null) {
            return null;
        }
        $this->entityManager->wrapInTransaction(function () use ($user, $stopped): void {
            $user->textReply($stopped, $this->clock->now());
            $this->entityManager->flush();
            if (!$user->wantsTexts()) {
                $this->consents()->withdraw((int) $user->id(), TextConsent::PURPOSE);
            } elseif (!$this->consents()->stands((int) $user->id(), TextConsent::PURPOSE)) {
                $this->consents()->give((int) $user->id(), TextConsent::PURPOSE, TextConsent::START);
            }
        });

        return $user->id();
    }

    /**
     * Written in the same transaction as the account's own columns, which are a copy for sending texts.
     */
    private function consents(): ConsentRecords
    {
        return new ConsentRecords($this->entityManager->getConnection(), $this->clock);
    }

    /**
     * Gives everyone who chose this language the site's default one again (null), for example after the site stopped
     * being written in it.
     *
     * @return int how many people had chosen it
     */
    public function forgetLocale(string $locale): int
    {
        $changed = $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.locale', ':none')
            ->where('u.locale = :locale')
            ->setParameter('none', null)
            ->setParameter('locale', $locale)
            ->getQuery()
            ->execute();

        return is_int($changed) ? $changed : 0;
    }

    /**
     * Removes the accounts still waiting for their email address to be confirmed that were made before this time.
     *
     * @return int how many were removed
     */
    public function removeUnverified(\DateTimeImmutable $madeBefore): int
    {
        $removed = $this->entityManager->createQueryBuilder()
            ->delete(User::class, 'u')
            ->where('u.status = :status')
            ->andWhere('u.createdAt < :before')
            ->setParameter('status', UserStatus::Unverified->value)
            ->setParameter('before', $madeBefore, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();

        return is_int($removed) ? $removed : 0;
    }

    public function find(int $id): ?User
    {
        return $this->entityManager->find(User::class, $id);
    }

    public function reload(int $id): void
    {
        $user = $this->find($id);
        if ($user !== null) {
            $this->entityManager->refresh($user);
        }
    }

    /**
     * Finds a user by email address, whatever its case or surrounding spaces.
     */
    public function findAccounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<User> */
        return $this->entityManager->getRepository(User::class)->findBy(['id' => array_values(array_unique($ids))], ['id' => 'ASC']);
    }

    public function findByEmail(string $email): ?User
    {
        return $this->entityManager->getRepository(User::class)
            ->findOneBy(['email' => User::normalizeEmail($email)]);
    }

    /**
     * Saves a new user (which gets its id) or the changes to an existing one.
     *
     * @throws UserException when another account already uses the email address
     */
    public function save(User $user): void
    {
        $existing = $this->findByEmail($user->email());
        if ($existing !== null && $existing !== $user) {
            throw new UserException(new Message('Another account already uses {email}.', ['email' => $user->email()]));
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    public function findAccount(int $id): ?Account
    {
        return $this->find($id);
    }

    public function findAccountByEmail(string $email): ?Account
    {
        return $this->findByEmail($email);
    }

    public function saveAccount(Account $account): void
    {
        if (!$account instanceof User) {
            throw new UserException(new Message('Only accounts found here can be saved here, not a {class}.', ['class' => $account::class]));
        }

        $this->save($account);
    }

    /**
     * @return list<User> ordered by id
     */
    public function all(): array
    {
        /** @var list<User> */
        return $this->entityManager->getRepository(User::class)->findBy([], ['id' => 'ASC']);
    }

    public function count(): int
    {
        return $this->entityManager->getRepository(User::class)->count();
    }

    public function namesOf(int $userId): ?array
    {
        $user = $this->find($userId);

        return $user === null || $user->isFormerUser() ? null : ['first' => $user->firstName(), 'display' => $user->effectiveName()];
    }

    public function preferencesOf(int $userId): ?ViewerPreferences
    {
        $user = $this->find($userId);

        return $user === null ? null : new ViewerPreferences($user->locale(), $user->timezone(), $user->adminReducedMotion(), $user->adminLargerText());
    }
}
