<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

/**
 * The environment variables SightPress reads, and those of the skeleton's Docker setup. Core's are listed here and
 * checked against the code: every upper-case name in `src/` that looks like a variable must be listed (or be one of
 * the request values PHP sets), and every listed one must still be in the code. The Docker ones are read from the
 * skeleton's `.env.example`, with its comments.
 */
final readonly class EnvironmentVariables
{
    /** Values the web server or PHP sets for each request: not configuration. */
    private const array REQUEST_VALUES = ['REMOTE_ADDR', 'REQUEST_METHOD', 'HTTP_HOST', 'SERVER_NAME', 'REQUEST_SCHEME'];

    /** @var array<string, array{string, string}> name => [default, what it does] */
    private const array CORE = [
        'APP_ENV' => ['`production`', 'The environment: `production`, `staging`, `dev` or `test`. Anything but `production` asks search engines not to index pages and shows more detail on errors in `dev`.'],
        'APP_DEBUG' => ['`1` when `APP_ENV` is `dev`, else `0`', 'Shows the details of errors. Never on a live website.'],
        'APP_SECRET' => ['None', 'At least 32 random characters. Encrypts each website\'s database address in `config/sites.php` and keys rate limits and hashes: without it SightPress can\'t reach the websites. Keep a copy with your backups.'],
        'MAILER_DSN' => ['`null://null` (nothing is sent)', 'How email is sent, for example `smtp://user:password@smtp.example.org:587`.'],
        'SESSION_REDIS_DSN' => ['None', 'The Redis server for sign-ins when `session.store` is `redis`, for example `redis://redis:6379`.'],
        'CACHE_REDIS_DSN' => ['`SESSION_REDIS_DSN`', 'The Redis server for caches when `cache.store` is `redis`.'],
        'PRIVACY_ERASURE_KEY' => ['A key made from `APP_SECRET`', 'At least 32 random characters: the key of the hashes in each website\'s erasure log, so deleted accounts can be deleted again after a backup is restored.'],
        'ASSISTANT_API_KEY' => ['None', 'The API key of the AI service set in `assistant.provider`.'],
        'SMS_API_KEY' => ['None', 'The key of the text message provider set in `sms.provider`.'],
        'SIGHTPRESS_S3_ACCESS_KEY' => ['None', 'The access key `site:storage:s3` stores for a website\'s bucket, so it isn\'t typed on the command line.'],
        'SIGHTPRESS_S3_SECRET_KEY' => ['None', 'The secret key that goes with `SIGHTPRESS_S3_ACCESS_KEY`.'],
        'SIGHTPRESS_AWS_ACCESS_KEY_ID' => ['None', 'The AWS key `site:storage:provision --provider=aws` uses to create a bucket and CDN.'],
        'SIGHTPRESS_AWS_SECRET_ACCESS_KEY' => ['None', 'The secret that goes with `SIGHTPRESS_AWS_ACCESS_KEY_ID`.'],
        'SIGHTPRESS_CLOUDFLARE_ACCOUNT_ID' => ['None', 'The Cloudflare account `site:storage:provision --provider=cloudflare` uses.'],
        'SIGHTPRESS_CLOUDFLARE_API_TOKEN' => ['None', 'The Cloudflare API token it uses.'],
        'SIGHTPRESS_CLOUDFLARE_ZONE_ID' => ['None', 'The Cloudflare zone of the CDN domain.'],
        'SIGHTPRESS_PROVISION_FROM_ADMIN' => ['Off', 'Set to `1` to let website admins create cloud storage from the admin panel with the keys above.'],
        'SIGHTPRESS_BODY_REFUSED' => ['None', 'Not a variable you set: the web server sets it (`fastcgi_param SIGHTPRESS_BODY_REFUSED 1`) on its "request too large" page, so SightPress can explain the limit.'],
    ];

    public function __construct(private string $root, private ?string $skeleton)
    {
    }

    public function markdown(): string
    {
        $this->check();
        $rows = [];
        foreach (self::CORE as $name => [$default, $what]) {
            $rows[] = [Html::code($name), Html::text($default), Html::text($what)];
        }
        $html = Html::table('Environment variables SightPress reads', ['Variable', 'Default', 'What it does'], $rows) . "\n";

        if ($this->skeleton !== null) {
            $rows = [];
            foreach ($this->dockerVariables() as $name => [$value, $what]) {
                if (!isset(self::CORE[$name])) {
                    $rows[] = [Html::code($name), $value === '' ? '' : Html::code($value), Html::text($what)];
                }
            }
            $html .= Html::table(
                'Variables of the Docker setup (the skeleton\'s .env.example), and their example values',
                ['Variable', 'Value in .env.example', 'What it does'],
                $rows,
                ['', 'Empty', 'See the comment above it in .env.example'],
            ) . "\n";
        }

        return $html;
    }

    private function check(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                preg_match_all('/\'([A-Z][A-Z0-9]*_[A-Z0-9_]+)\'/', (string) file_get_contents($file->getPathname()), $matches);
                foreach ($matches[1] as $name) {
                    $found[$name] = true;
                }
            }
        }
        foreach (array_keys($found) as $name) {
            if (!isset(self::CORE[$name]) && !in_array($name, self::REQUEST_VALUES, true) && !str_starts_with($name, 'HTTP_')) {
                throw new ReferenceException(sprintf('The code uses "%s", which looks like an environment variable but isn\'t listed in tools/docs-reference/EnvironmentVariables.php.', $name));
            }
        }
        foreach (array_keys(self::CORE) as $name) {
            if (!isset($found[$name])) {
                throw new ReferenceException(sprintf('tools/docs-reference/EnvironmentVariables.php lists "%s", but the code doesn\'t read it any more.', $name));
            }
        }
    }

    /**
     * @return array<string, array{string, string}> name => [value, the comment above it]
     */
    private function dockerVariables(): array
    {
        $file = $this->skeleton . '/.env.example';
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false) {
            throw new ReferenceException(sprintf('Could not read %s.', $file));
        }
        $variables = [];
        $comment = [];
        $own = [];
        $current = null;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                $comment = [];
            } elseif (preg_match('/^#?([A-Z][A-Z0-9_]*)=(.*)$/', $line, $match) === 1) {
                $variables[$match[1]] = [$match[2], isset($own[$match[1]]) ? self::describe([$own[$match[1]]]) : self::describe($comment)];
            } elseif (preg_match('/^#\s+([A-Z][A-Z0-9_]*)\s{2,}(.+)$/', $line, $match) === 1) {
                // A list in the comment that says what each variable of the block does.
                $current = $match[1];
                $own[$current] = $match[2];
            } elseif ($current !== null && preg_match('/^#\s{4,}(\S.*)$/', $line, $match) === 1) {
                $own[$current] .= ' ' . $match[1];
            } elseif (str_starts_with($line, '#')) {
                $current = null;
                $comment[] = ltrim(substr($line, 1));
            }
        }

        return $variables;
    }

    /**
     * The first sentence of the comment block above a variable.
     *
     * @param list<string> $comment
     */
    private static function describe(array $comment): string
    {
        $text = trim(preg_replace('/\s+/', ' ', implode(' ', $comment)) ?? '');
        if (preg_match('/^(.+?[.:])(\s|$)/u', $text, $match) === 1) {
            $text = $match[1];
        }

        return $text === '' ? '' : ucfirst(rtrim($text, ':.')) . '.';
    }
}
