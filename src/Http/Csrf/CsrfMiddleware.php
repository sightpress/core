<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Csrf;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Tenant\SiteContext;

/**
 * Checks the CSRF token of every state-changing request (`POST`, `PUT`, `PATCH`, `DELETE`); a missing or wrong token
 * answers 403 with a page that explains the form expired. Every request gets {@see CsrfTokens} for its forms.
 *
 * Forms anyone may send without an account ({@see PUBLIC_FORMS}) carry a signed token instead of one from the session,
 * so showing them sets no cookie (GD-6); they must also come from a page of this site, which browsers say in
 * `Sec-Fetch-Site` and `Origin`.
 *
 * A request whose body isn't a form (a part of a large file) sends the token in `X-CSRF-Name` and `X-CSRF-Value`. The
 * guard's own header names contain underscores, which nginx drops by default.
 */
final readonly class CsrfMiddleware implements MiddlewareInterface
{
    public const string NAME_HEADER = 'X-CSRF-Name';

    public const string VALUE_HEADER = 'X-CSRF-Value';

    private const array STATE_CHANGING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Addresses a service calls without a session, which check a signature of their own instead: the text message
     * provider's webhook (N-2).
     */
    public const array SIGNED = ['/_sms/webhook'];

    /** Addresses forms without a session are sent to; each form says its id in {@see FORM_FIELD}. */
    public const array PUBLIC_FORMS = ['/contact-form'];

    public const string FORM_FIELD = 'form';

    public function __construct(
        private ResponseFactoryInterface $responses,
        private FormTokens $forms,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $tokens = new CsrfTokens(Session::fromRequest($request), $this->responses, $this->forms, self::site($request));
        $request = $request->withAttribute(CsrfTokens::class, $tokens);

        if (strtoupper($request->getMethod()) === 'POST' && in_array($request->getUri()->getPath(), self::PUBLIC_FORMS, true)) {
            if (!self::isFromThisSite($request) || !$this->isSigned($request)) {
                throw new CsrfTokenMismatchException($request);
            }

            return $handler->handle($request);
        }

        if (in_array(strtoupper($request->getMethod()), self::STATE_CHANGING, true) && !in_array($request->getUri()->getPath(), self::SIGNED, true)) {
            $guard = $tokens->guard();
            if ($request->hasHeader(self::NAME_HEADER) && $request->hasHeader(self::VALUE_HEADER)) {
                $request = $request
                    ->withHeader($guard->getTokenNameKey(), $request->getHeaderLine(self::NAME_HEADER))
                    ->withHeader($guard->getTokenValueKey(), $request->getHeaderLine(self::VALUE_HEADER));
            }

            return $guard->process($request, $handler);
        }

        return $handler->handle($request);
    }

    private function isSigned(ServerRequestInterface $request): bool
    {
        $body = $request->getParsedBody();
        $form = is_array($body) ? $body[self::FORM_FIELD] ?? null : null;
        $token = is_array($body) ? $body[FormTokens::FIELD] ?? null : null;

        return is_string($form) && is_string($token) && $this->forms->verifies(self::site($request), $form, $token);
    }

    /**
     * Whether the browser says a page of this site sent the form. Browsers too old to say are judged by the token.
     */
    private static function isFromThisSite(ServerRequestInterface $request): bool
    {
        $fetch = $request->getHeaderLine('Sec-Fetch-Site');
        if ($fetch !== '') {
            return in_array($fetch, ['same-origin', 'none'], true);
        }
        $origin = $request->getHeaderLine('Origin');

        return $origin === '' || strcasecmp((string) parse_url($origin, PHP_URL_HOST), $request->getUri()->getHost()) === 0;
    }

    private static function site(ServerRequestInterface $request): string
    {
        return SiteContext::fromRequest($request)->site->id ?? '';
    }
}
