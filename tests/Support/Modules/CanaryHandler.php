<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Modules;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fails with the person the request names (H-1.8): `/canary?how=exception` throws an exception naming them,
 * `how=database` gives a second account their email address (a unique constraint), `how=outbound` calls a
 * service that answers 500 with their details in the address, `how=refused` calls their IP address.
 */
final readonly class CanaryHandler implements RequestHandlerInterface
{
    public function __construct(private Connection $connection, private HttpClientInterface $http)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $fields = [...$request->getQueryParams(), ...(array) $request->getParsedBody()];
        $email = self::text($fields['email'] ?? null);
        $phone = self::text($fields['phone'] ?? null);
        $address = self::text($request->getServerParams()['REMOTE_ADDR'] ?? null);

        return match ($fields['how'] ?? null) {
            'database' => throw new RuntimeException('not reached: ' . $this->connection->update('users', ['email' => $email], ['email' => 'other@example.org'])),
            'outbound' => throw new RuntimeException('not reached: ' . $this->http->request('GET', 'https://api.cloudflare.com/client/v4/accounts?' . http_build_query(['email' => $email, 'phone' => $phone, 'ip' => $address]))->getContent()),
            'refused' => throw new RuntimeException('not reached: ' . $this->http->request('GET', 'https://' . $address . '/')->getStatusCode()),
            default => throw new RuntimeException(sprintf('Could not save %s %s <%s>, %s, from %s.', self::text($fields['first_name'] ?? null), self::text($fields['last_name'] ?? null), $email, $phone, $address)),
        };
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
