<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Privacy\Export\DataExports;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Tenant\Site;
use Slim\Exception\HttpNotFoundException;

/**
 * The ZIP of a download of data (`/account/data/download/{id}`, GD-3), for whoever asked for it only. Anyone else,
 * an expired one or one that isn't ready gets "page not found", so its existence isn't given away.
 */
final readonly class DownloadHandler implements RequestHandlerInterface
{
    public const string PATH = '/account/data/download';

    public const string ID_ATTRIBUTE = 'id';

    public function __construct(
        private DataExports $exports,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private ClockInterface $clock,
        private Site $site,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request)->userId;
        $id = $request->getAttribute(self::ID_ATTRIBUTE);
        $zip = $actor === null || !is_string($id) || preg_match('/^\d{1,10}$/', $id) !== 1 ? null : $this->exports->download((int) $id, $actor, $this->clock->now());
        if ($zip === null) {
            throw new HttpNotFoundException($request);
        }

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="%s-data.zip"', $this->site->slug))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody($this->streams->createStream($zip));
    }
}
