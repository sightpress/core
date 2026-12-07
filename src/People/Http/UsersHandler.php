<?php

declare(strict_types=1);

namespace SightPress\Core\People\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\People\Invitations;
use SightPress\Core\People\PeopleTable;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\RoleGrants;
use SightPress\Core\User\Contract\AccountDirectory;
use SightPress\Core\User\Contract\AccountRoster;
use SightPress\Core\User\Contract\AccountSummary;
use Slim\Exception\HttpForbiddenException;

/**
 * `/admin/users`: everyone with an account, as a data table that can be sorted by each column (the headers are
 * links; the sorted one has `aria-sort` and the caption says how it is sorted), {@see PeopleTable::PER_PAGE} people
 * at a time with plain links to the others (sorted and paged in the database, H-2.9), and the invitations that
 * haven't been accepted yet. Needs `user.manage`.
 */
final readonly class UsersHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/users';
    public const string PERMISSION = 'user.manage';

    /** Sortable columns: query value => header. */
    public const array COLUMNS = [
        'name' => 'Name',
        'full_name' => 'Full name',
        'email' => 'Email address',
        'role' => 'Role',
        'status' => 'Status',
    ];

    public const array STATUSES = [
        AccountSummary::ACTIVE => 'Active',
        AccountSummary::PENDING => 'Hasn’t set a password yet',
        AccountSummary::DEACTIVATED => 'Deactivated',
        AccountSummary::UNVERIFIED => 'Hasn’t confirmed their email address yet',
    ];

    public function __construct(
        private AdminScreens $screens,
        private AccountRoster $accounts,
        private AccountDirectory $directory,
        private RoleGrants $roles,
        private Invitations $invitations,
        private PeopleTable $table,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!$actor->has(self::PERMISSION)) {
            throw new HttpForbiddenException($request);
        }
        $query = $request->getQueryParams();
        $sort = is_string($query['sort'] ?? null) && isset(self::COLUMNS[$query['sort']]) ? $query['sort'] : 'name';
        $order = ($query['order'] ?? null) === 'descending' ? 'descending' : 'ascending';

        $total = $this->table->count();
        $pages = max(1, (int) ceil($total / PeopleTable::PER_PAGE));
        $page = is_string($query['page'] ?? null) && ctype_digit($query['page']) ? min($pages, max(1, (int) $query['page'])) : 1;
        $ids = $this->table->ids($sort, $order === 'descending', ($page - 1) * PeopleTable::PER_PAGE);
        $summaries = $this->accounts->summariesOf($ids);
        $roles = $this->roles->rolesOf($ids);
        $rows = [];
        foreach ($ids as $id) {
            if (isset($summaries[$id])) {
                $rows[] = [
                    'account' => $summaries[$id],
                    'role' => isset($roles[$id]) ? $roles[$id]->label : 'No role',
                    'status' => self::STATUSES[$summaries[$id]->status] ?? $summaries[$id]->status,
                ];
            }
        }

        $open = $this->invitations->open();
        $inviters = [];
        foreach ($this->directory->findAccounts(array_values(array_filter(array_map(static fn ($invitation): ?int => $invitation->invitedBy, $open), static fn (?int $id): bool => $id !== null))) as $inviter) {
            $inviters[(int) $inviter->id()] = $inviter->effectiveName();
        }
        $invitations = array_map(fn ($invitation): array => [
            'invitation' => $invitation,
            'role' => $this->roles->find($invitation->role)->label ?? $invitation->role,
            'by' => $invitation->invitedBy === null ? null : ($inviters[$invitation->invitedBy] ?? null),
        ], $open);

        return $this->screens->render($request, '@people/users.html.twig', [
            'rows' => $rows,
            'total' => $total,
            'paging' => [
                'page' => $page,
                'pages' => $pages,
                'from' => min($total, ($page - 1) * PeopleTable::PER_PAGE + 1),
                'to' => min($total, $page * PeopleTable::PER_PAGE),
                'url' => self::PATH . '?sort=' . $sort . '&order=' . $order . '&page=%d',
            ],
            'columns' => self::COLUMNS,
            'sort' => $sort,
            'order' => $order,
            'invitations' => $invitations,
            'can_invite' => $actor->has(InviteHandler::PERMISSION),
        ]);
    }
}
