<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Privacy\Consent\YourConsents;
use SightPress\Core\Privacy\Export\DataExports;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Privacy\DataSetSummaries;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\TemplateRenderer;

/**
 * *My account → Your data* (`/account/data`, GD-3): what the site keeps about the person, in plain language, from
 * the inventory of the modules that are on, and *Download your data*. Never indexed; only for the signed-in person.
 */
final readonly class YourDataHandler implements RequestHandlerInterface
{
    public const string PATH = '/account/data';

    public function __construct(
        private TemplateRenderer $templates,
        private ResponseFactoryInterface $responses,
        private DataSetSummaries $summaries,
        private PrivacyText $text,
        private Site $site,
        private DataExports $exports,
        private ClockInterface $clock,
        private YourConsents $consents,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $userId = Actor::fromRequest($request)->userId;
        if ($userId === null) {
            return $this->responses->createResponse(303)->withHeader('Location', '/login?' . http_build_query(['return' => self::PATH]));
        }
        $now = $this->clock->now();
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            $body = is_array($body) ? $body : [];
            if (($body['op'] ?? null) === 'withdraw') {
                return $this->withdraw($request, $userId, is_string($body['purpose'] ?? null) ? $body['purpose'] : '');
            }
            $this->exports->request($userId, $userId, $now);
            Flash::add(Session::fromRequest($request), new Message('We are preparing your download. We’ll email you when it is ready, usually within a few minutes.'));

            return $this->responses->createResponse(303)->withHeader('Location', self::PATH . '#data-download-title');
        }

        return $this->templates->response($request, '@privacy/your-data.html.twig', [
            'title' => $this->text->core(new Message('Your data'), $this->text->locale($request)),
            'site_name' => $this->site->name,
            'messages' => Flash::take(Session::fromRequest($request)),
            'sets' => $this->summaries->of($request),
            'consents' => $this->consents->of($userId, $this->text->locale($request)),
            'not_stored' => \SightPress\Core\Privacy\Contract\PersonalDataInventory::notStored(),
            'export' => $this->exports->latest($userId, $userId),
            'now' => $now,
            'action' => self::PATH,
            'download_path' => DownloadHandler::PATH,
        ])->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function withdraw(ServerRequestInterface $request, int $userId, string $purpose): ResponseInterface
    {
        if ($this->consents->withdraw($userId, $purpose)) {
            Flash::add(Session::fromRequest($request), new Message('You have withdrawn your consent. It stopped at once.'));
        }

        return $this->responses->createResponse(303)->withHeader('Location', self::PATH . '#data-consents-title');
    }
}
