<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Privacy\Export\DataExports;
use SightPress\Core\Privacy\DataSetSummaries;
use SightPress\Core\Template\Message;

/**
 * *People → (person) → Data* (`/admin/users/{id}/data`, GD-3): what the site keeps about the person and a download
 * of it, for people who manage people or privacy, to answer a request for their data. The download is for whoever
 * asked for it only.
 */
final readonly class UserDataHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/users/{id}/data';

    public function __construct(
        private AdminScreens $screens,
        private UserDataTarget $target,
        private DataSetSummaries $summaries,
        private DataExports $exports,
        private Erasures $erasures,
        private ClockInterface $clock,
    ) {
    }

    public static function path(int $id): string
    {
        return str_replace('{id}', (string) $id, self::PATH);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$actorId, $account, $userId] = $this->target->of($request);
        $now = $this->clock->now();
        if ($request->getMethod() === 'POST') {
            $this->exports->request($userId, $actorId, $now);

            return $this->screens->redirect($request, self::path($userId), new Message('We are preparing the download of the data of {name}. We’ll email you when it is ready, usually within a few minutes.', ['name' => $account->effectiveName()]));
        }

        return $this->screens->render($request, '@privacy/user-data.html.twig', [
            'name' => $account->effectiveName(),
            'user_path' => '/admin/users/' . $userId,
            'sets' => $this->summaries->of($request),
            'export' => $this->exports->latest($userId, $actorId),
            'now' => $now,
            'own' => $actorId === $userId,
            'waiting' => $this->erasures->waiting($userId),
            'delete_path' => DeleteUserHandler::path($userId),
            'action' => self::path($userId),
            'download_path' => DownloadHandler::PATH,
        ]);
    }
}
