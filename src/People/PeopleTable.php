<?php

declare(strict_types=1);

namespace SightPress\Core\People;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use SightPress\Core\User\Contract\AccountRoster;

/**
 * The order of the people table (`/admin/users`), a screenful at a time (H-2.9): sorting and paging happen in the
 * database, so the table reads the same with ten people or ten thousand. It only answers which accounts come where;
 * their details come from {@see AccountRoster::summariesOf()} and their roles from the roles contract.
 *
 * It reads the tables of the accounts and of their roles directly (read-only), because ordering by role joins both;
 * erased accounts ({@see AccountRoster::FORMER_USER_DOMAIN}) are left out, as the roster leaves them out. Text is
 * compared in lower case, so the order doesn't depend on the database's collation for capitals.
 */
final readonly class PeopleTable
{
    /** Rows per screenful. */
    public const int PER_PAGE = 50;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * How many accounts the table lists in all.
     */
    public function count(): int
    {
        $count = $this->accounts()->select('COUNT(*)')->executeQuery()->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The ids of one screenful of accounts in the order of a column (`name`, `full_name`, `email`, `role`,
     * `status`); people who sort the same come in the order their accounts were made.
     *
     * @return list<int>
     */
    public function ids(string $sort, bool $descending, int $offset, int $limit = self::PER_PAGE): array
    {
        $direction = $descending ? 'DESC' : 'ASC';
        $query = $this->accounts()->select('u.id')->setFirstResult(max(0, $offset))->setMaxResults($limit);
        $keys = match ($sort) {
            'full_name' => ['LOWER(u.first_name)', 'LOWER(u.last_name)'],
            'email' => ['LOWER(u.email)'],
            // The labels' order (Active, Deactivated, Hasn't confirmed …, Hasn't set a password …).
            'status' => ["CASE u.status WHEN 'active' THEN 0 WHEN 'deactivated' THEN 1 WHEN 'unverified' THEN 2 ELSE 3 END"],
            'role' => ["COALESCE((SELECT MIN(LOWER(r.label)) FROM user_role ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id), 'no role')"],
            default => ['LOWER(COALESCE(u.display_name, u.first_name))'],
        };
        foreach ([...$keys, 'u.id'] as $key) {
            $query->addOrderBy($key, $direction);
        }

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $query->executeQuery()->fetchFirstColumn());
    }

    private function accounts(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->from('users', 'u')
            ->where('u.email NOT LIKE :former')
            ->setParameter('former', '%@' . AccountRoster::FORMER_USER_DOMAIN, ParameterType::STRING);
    }
}
