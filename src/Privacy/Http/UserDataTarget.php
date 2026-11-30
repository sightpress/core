<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Privacy\PrivacyModule;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\User\Contract\Account;
use SightPress\Core\User\Contract\Accounts;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Whose data someone who manages people or privacy works on (`/admin/users/{id}/…`, GD-3, GD-4).
 */
final readonly class UserDataTarget
{
    public const string ID_ATTRIBUTE = 'id';

    /** Either is enough. */
    public const array PERMISSIONS = ['user.manage', PrivacyModule::MANAGE];

    public function __construct(private Accounts $accounts)
    {
    }

    /**
     * @return array{int, Account, int} who asks, the account and its id
     *
     * @throws HttpForbiddenException
     * @throws HttpNotFoundException when there is no such account, or it was erased
     */
    public function of(ServerRequestInterface $request): array
    {
        $actor = Actor::fromRequest($request);
        if ($actor->userId === null || !array_any(self::PERMISSIONS, $actor->has(...))) {
            throw new HttpForbiddenException($request);
        }
        $id = $request->getAttribute(self::ID_ATTRIBUTE);
        $account = is_string($id) && preg_match('/^\d{1,10}$/', $id) === 1 ? $this->accounts->findAccount((int) $id) : null;
        $userId = $account?->id();
        if ($account === null || $userId === null || $account->isFormerUser()) {
            throw new HttpNotFoundException($request);
        }

        return [$actor->userId, $account, $userId];
    }
}
