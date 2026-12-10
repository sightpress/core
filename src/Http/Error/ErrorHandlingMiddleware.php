<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Error;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Infrastructure\Logging\PersonalDataScrubber;
use Throwable;

/**
 * Catches every exception from the inner middleware and handlers and answers with an error page. First it tells the
 * logs which personal values this request holds (the client's address, names and addresses typed in the form), so
 * they are masked in every log line written while it is answered (H-1.8).
 */
final readonly class ErrorHandlingMiddleware implements MiddlewareInterface
{
    public function __construct(private ErrorResponder $responder, private PersonalDataScrubber $scrubber)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->scrubber->rememberRequest($request);
        try {
            return $handler->handle($request);
        } catch (Throwable $exception) {
            return $this->responder->respond($request, $exception);
        }
    }
}
