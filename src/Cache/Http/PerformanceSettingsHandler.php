<?php

declare(strict_types=1);

namespace SightPress\Core\Cache\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Cache\PageCacheClearing;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Template\Message;
use Slim\Exception\HttpForbiddenException;

/**
 * *Site settings → Performance* (`/admin/settings/performance`, H-2.1), for people with `cache.manage`: whether
 * pages are kept ready (the page cache), that they update by themselves when anything changes, and a *Clear the page
 * cache* button for a change made outside SightPress. The store and the times come from whoever runs the server
 * (`cache` in `config/tenant.php`), so the screen shows them and doesn't change them.
 */
final readonly class PerformanceSettingsHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/settings/performance';

    public const string PERMISSION = 'cache.manage';

    public function __construct(
        private AdminScreens $screens,
        private PageCacheClearing $clearing,
        private TenantCache $config,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!$actor->has(self::PERMISSION)) {
            throw new HttpForbiddenException($request);
        }
        if ($request->getMethod() === 'POST') {
            $this->clearing->clear($actor->userId);

            return $this->screens->redirect($request, self::PATH, new Message('The page cache is cleared. Each page is made again the next time someone visits it.'));
        }

        return $this->screens->render($request, '@cache/performance-settings.html.twig', [
            'action' => self::PATH,
            'enabled' => $this->config->enabled,
            'shared' => $this->config->store !== TenantCache::FILES,
            'minutes' => intdiv($this->config->ttl, 60),
            'cdn_seconds' => $this->config->sharedMaxAge,
        ]);
    }
}
