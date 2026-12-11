<?php

declare(strict_types=1);

namespace SightPress\Core\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The request PHP received, as a PSR-7 request. A `Host` header that isn't a host name with an optional port
 * (`example.org:99999`, `a b`, `a@b`) gives a request without a host, which no site answers, instead of an error
 * before the application starts (ADR-0094, area 1).
 */
final class ServerRequestFromGlobals
{
    public static function fromGlobals(): ServerRequestInterface
    {
        $server = $_SERVER;
        // The web server's own list when it has one: rebuilt from `$_SERVER`, a header whose value is "0" (tus's
        // `Upload-Offset: 0`) would be lost.
        $headers = function_exists('getallheaders') ? getallheaders() : ServerRequestCreator::getHeadersFromServer($server);
        $post = null;
        if (strtoupper(is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET') === 'POST') {
            $type = $headers['Content-Type'] ?? $headers['content-type'] ?? '';
            if (in_array(strtolower(trim(explode(';', is_string($type) ? $type : '', 2)[0])), ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
                $post = $_POST;
            }
        }

        return self::create($server, $headers, $_COOKIE, $_GET, $post, $_FILES, self::input());
    }

    /**
     * @param array<array-key, mixed>       $server
     * @param array<array-key, mixed>       $headers
     * @param array<array-key, mixed>       $cookies
     * @param array<array-key, mixed>       $query
     * @param array<array-key, mixed>|null  $post
     * @param array<array-key, mixed>       $files
     * @param resource|string|null          $body
     */
    public static function create(array $server, array $headers = [], array $cookies = [], array $query = [], ?array $post = null, array $files = [], mixed $body = null): ServerRequestInterface
    {
        $server['REQUEST_METHOD'] ??= 'GET';
        $host = $server['HTTP_HOST'] ?? null;
        if ($host !== null && (!is_string($host) || preg_match('/^[a-z0-9.\-]{1,253}(?::\d{1,5})?$/i', $host) !== 1 || (int) (explode(':', $host)[1] ?? '0') > 65535)) {
            unset($server['HTTP_HOST'], $server['SERVER_NAME']);
            $headers = array_filter($headers, static fn (int|string $name): bool => strtolower((string) $name) !== 'host', ARRAY_FILTER_USE_KEY);
        }
        $factory = new Psr17Factory();
        /** @var array<string, string|list<string>> $headers */
        /** @var array<string, string> $cookies */
        /** @var array<string, mixed> $query */
        /** @var array<string, mixed> $files */
        return new ServerRequestCreator($factory, $factory, $factory, $factory)->fromArrays($server, $headers, $cookies, $query, $post, $files, $body);
    }

    /**
     * @return resource|null
     */
    private static function input(): mixed
    {
        $input = fopen('php://input', 'r');

        return $input === false ? null : $input;
    }
}
