<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Error;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;

/**
 * 503: the site is in maintenance mode (H-4.2), while `upgrade` runs or after `maintenance:on`. Its page names the
 * site, says it is being updated, adds the operator's message if there is one, and asks crawlers and browsers to come
 * back later (`Retry-After`) without keeping or indexing it.
 */
final class SiteInMaintenanceException extends HttpException implements RetryAfter
{
    /** Seconds a visitor or crawler is asked to wait: updates take minutes. */
    public const int RETRY_AFTER = 300;

    protected string $title = '503 Service Unavailable';

    /**
     * @param non-empty-string|null $notice the operator's message, shown as written
     */
    public function __construct(
        ServerRequestInterface $request,
        public readonly string $siteName,
        public readonly ?string $notice = null,
    ) {
        parent::__construct($request, 'The site is in maintenance mode.', 503);
    }

    public function retryAfter(): int
    {
        return self::RETRY_AFTER;
    }
}
