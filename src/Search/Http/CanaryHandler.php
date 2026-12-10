<?php

declare(strict_types=1);

namespace SightPress\Core\Search\Http;

use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Template\TemplateRenderer;

final readonly class CanaryHandler
{
    public function __construct(private TemplateRenderer $templates)
    {
    }

    public function handle(ServerRequestInterface $request): string
    {
        $q = $request->getQueryParams()['q'] ?? '';

        return $this->templates->render($request, '@search/canary.html.twig', ['canary' => is_string($q) ? $q : '']);
    }
}
