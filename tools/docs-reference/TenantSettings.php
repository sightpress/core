<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use Closure;
use SightPress\Core\Media\MediaLimits;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tenant\TenantRetention;
use SightPress\Core\Tenant\TenantSms;
use Throwable;

/**
 * Every key of `config/tenant.php`. The keys and what they mean are listed here; the defaults are read from the
 * settings SightPress makes from an empty file, so they can't drift. Three checks keep the list complete:
 * every listed key must be refused when given a wrong value (so it is really read), every key named in a
 * `Tenant setting "…"` message in the code must be listed, and every section the code reads must be listed.
 */
final class TenantSettings
{
    private const string PROJECT = '/srv/sightpress';

    /** The files that read `config/tenant.php`. */
    private const array SOURCES = [
        'src/Tenant/TenantConfig.php',
        'src/Tenant/TenantAssistant.php',
        'src/Tenant/TenantThemes.php',
        'src/Tenant/TenantMediaLimits.php',
        'src/Tenant/TenantPolicies.php',
        'src/Tenant/TenantSms.php',
        'src/Tenant/TenantRetention.php',
        'src/Tenant/TenantCache.php',
        'src/Tenant/TwoStepPolicy.php',
        'src/Http/Proxy/TrustedProxies.php',
    ];

    public function __construct(private readonly string $root)
    {
    }

    public function markdown(): string
    {
        $defaults = TenantConfig::fromArray([], self::PROJECT, ['APP_ENV' => 'production'], false);
        $this->check();

        $html = '';
        foreach (self::sections() as $caption => $settings) {
            $rows = [];
            foreach ($settings as $key => [$values, $default, $what]) {
                $rows[] = [Html::code($key), Html::text($values), Html::text($default($defaults)), Html::text($what)];
            }
            $html .= Html::table($caption, ['Key', 'Values', 'Default', 'What it does'], $rows, ['', '', 'None', '']) . "\n";
        }

        return $html;
    }

    /**
     * @return array<string, array<string, array{string, Closure(TenantConfig): string, string}>> caption => key => [values, default, what]
     */
    private static function sections(): array
    {
        $bytes = static fn (int $bytes): string => MediaLimits::describe($bytes);
        $bool = static fn (bool $value): string => $value ? '`true`' : '`false`';
        $text = static fn (?string $value): string => $value === null ? '' : '`' . $value . '`';
        $project = static fn (string $path): string => '`' . str_replace(self::PROJECT, '<project>', $path) . '`';
        $sections = [
            'Files, logs and language' => [
                'registry.path' => ['A file path', static fn (TenantConfig $c): string => $project($c->registryPath), 'The site registry: the list of websites and their databases.'],
                'sites_dir' => ['A folder path', static fn (TenantConfig $c): string => $project($c->sitesDir), 'Where each website keeps its files, one folder per website.'],
                'cache_dir' => ['A folder path', static fn (TenantConfig $c): string => $project($c->cacheDir), 'Compiled templates and other caches made from the code.'],
                'log.path' => ['A file path or a PHP stream such as `php://stderr`', static fn (TenantConfig $c): string => $project($c->logPath), 'Where SightPress writes its log.'],
                'log.level' => ['`debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert` or `emergency`', static fn (TenantConfig $c): string => '`' . strtolower($c->logLevel->getName()) . '`', 'The least serious message written to the log.'],
                'admin.default_locale' => ['A language and region code, such as `en-GB`', static fn (TenantConfig $c): string => '`' . $c->adminLocale . '`', 'The admin panel\'s language for people who haven\'t chosen one.'],
                'admin.draft_languages' => ['`true` or `false`', static fn (TenantConfig $c): string => $bool($c->draftLanguages), 'Also offer interface languages nobody has reviewed yet. For reviewers, never on a live website.'],
                'timezone' => ['A time zone such as `Europe/London`', static fn (TenantConfig $c): string => '`' . $c->defaultTimezone . '`', 'The time zone new websites start with.'],
            ],
            'Sign-ins and email' => [
                'session.store' => ['`database`, `redis`, `files`, or a class that keeps sessions', static fn (TenantConfig $c): string => '`' . $c->sessionStore . '`', 'Where sign-ins are kept. `redis` needs `SESSION_REDIS_DSN`; use `database` or `redis` on several servers.'],
                'session.path' => ['A folder path', static fn (TenantConfig $c): string => $project($c->sessionPath), 'Where sign-ins are kept when `session.store` is `files`.'],
                'session.idle_timeout' => ['Seconds, at least 60', static fn (TenantConfig $c): string => (string) $c->sessionIdleTimeout, 'How long a sign-in lasts without any activity.'],
                'mail.from' => ['An email address', static fn (TenantConfig $c): string => '`' . $c->mailFrom . '`', 'The address emails are sent from.'],
                'mail.from_name' => ['Text', static fn (TenantConfig $c): string => '`' . $c->mailFromName . '`', 'The name emails are sent from.'],
                'two_step' => ['`optional`, `required` or `off`', static fn (TenantConfig $c): string => '`' . $c->twoStep->value . '`', 'Whether websites may, must or must not ask for a code before important changes.'],
                'trusted_proxies' => ['A list of IP addresses or ranges such as `10.0.0.0/8`', static fn (TenantConfig $c): string => $c->trustedProxies === null ? '' : 'Set', 'The proxies and load balancers whose forwarded address and protocol are believed. None when not set.'],
            ],
            'Features and themes' => [
                'modules.defaults' => ['Module ids, each set to `true` or `false`', static fn (TenantConfig $c): string => $c->moduleDefaults === [] ? '' : 'Set', 'Whether each optional feature is on or off for new websites.'],
                'modules.locked' => ['Module ids, each set to `true` or `false`', static fn (TenantConfig $c): string => $c->moduleLocks === [] ? '' : 'Set', 'Optional features website admins can\'t turn on or off: `true` keeps one on, `false` keeps it off.'],
                'themes.allowed' => ['A list of theme ids, or `null` for every installed theme', static fn (TenantConfig $c): string => $c->themes->allowed === null ? 'Every installed theme' : implode(', ', $c->themes->allowed), 'The themes websites may use.'],
                'themes.default' => ['A theme id from `themes.allowed`', static fn (TenantConfig $c): string => '`' . $c->themes->default . '`', 'The theme new websites start with.'],
            ],
            'Files and uploads' => [
                'uploads.proxy_body_limit' => ['Bytes, or a size such as `65M`', static fn (TenantConfig $c): string => $c->uploadProxyBodyLimit === null ? '' : $bytes($c->uploadProxyBodyLimit), 'The largest request the web server in front of PHP accepts, so uploads are sent in parts below it.'],
                'uploads.temp_path' => ['A folder path, not under `public/`', static fn (TenantConfig $c): string => $project($c->uploadTempPath), 'Where the parts of a large upload wait. On several servers, a folder they all share.'],
                'uploads.max_chunked_bytes' => ['Bytes, or a size such as `5G`', static fn (TenantConfig $c): string => $bytes($c->maxChunkedBytes), 'The largest file that can be uploaded in parts.'],
                'media.limits.image' => ['A size such as `20M`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->defaults->imageBytes), 'The largest picture a website accepts, unless it sets its own.'],
                'media.limits.video' => ['A size such as `1G`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->defaults->videoBytes), 'The largest video a website accepts, unless it sets its own.'],
                'media.limits.audio' => ['A size such as `200M`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->defaults->audioBytes), 'The largest sound file a website accepts, unless it sets its own.'],
                'media.limits.document' => ['A size such as `50M`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->defaults->documentBytes), 'The largest document a website accepts, unless it sets its own.'],
                'media.limits.pixels' => ['A whole number of pixels', static fn (TenantConfig $c): string => number_format($c->mediaLimits->defaults->imagePixels), 'The largest picture, in pixels, a website accepts, unless it sets its own.'],
                'media.limits.max.image' => ['A size, at least `media.limits.image`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->ceiling->imageBytes), 'The most a website may set for pictures (`site:media:limits`).'],
                'media.limits.max.video' => ['A size, at least `media.limits.video`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->ceiling->videoBytes), 'The most a website may set for videos.'],
                'media.limits.max.audio' => ['A size, at least `media.limits.audio`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->ceiling->audioBytes), 'The most a website may set for sound files.'],
                'media.limits.max.document' => ['A size, at least `media.limits.document`', static fn (TenantConfig $c): string => $bytes($c->mediaLimits->ceiling->documentBytes), 'The most a website may set for documents.'],
                'media.limits.max.pixels' => ['A whole number, at least `media.limits.pixels`', static fn (TenantConfig $c): string => number_format($c->mediaLimits->ceiling->imagePixels), 'The most a website may set for picture size in pixels.'],
            ],
            'Your organisation\'s domains' => [
                'domain_policy' => ['`any`, or `[\'subdomain_of\' => \'example.org\']`', static fn (TenantConfig $c): string => $c->policies->subdomainOf === null ? '`any`' : '`' . $c->policies->subdomainOf . '`', 'The domains websites may use.'],
                'email_policy' => ['`any`, or `[\'domains\' => [\'example.org\']]`', static fn (TenantConfig $c): string => $c->policies->emailDomains === null ? '`any`' : implode(', ', $c->policies->emailDomains), 'The email addresses that may have an account.'],
                'domain_registration' => ['`off`, `on`, or `[\'domains\' => [\'example.org\']]` (some of the `email_policy` domains)', static fn (TenantConfig $c): string => $c->policies->registrationDomains === null ? '`off`' : implode(', ', $c->policies->registrationDomains), 'Whether people with an address at your organisation\'s domains may create an account on every website.'],
            ],
            'AI assistant' => [
                'assistant.provider' => ['An AI service id, or `null`', static fn (TenantConfig $c): string => $text($c->assistant->provider), 'The AI service websites use unless they choose their own.'],
                'assistant.model' => ['A model name, or `null`', static fn (TenantConfig $c): string => $text($c->assistant->model), 'The model of that service.'],
                'assistant.base_url' => ['An HTTPS address, or `null`', static fn (TenantConfig $c): string => $text($c->assistant->baseUrl), 'The service\'s address, for services you run yourself.'],
                'assistant.site_keys' => ['`true` or `false`', static fn (TenantConfig $c): string => $bool($c->assistant->siteKeys), 'Whether website admins may add their own API key.'],
                'assistant.allow_private_hosts' => ['`true` or `false`', static fn (TenantConfig $c): string => $bool($c->assistant->allowPrivateHosts), 'Whether the service may be on a private network address.'],
                'assistant.monthly_budget' => ['Tokens, 0 or more (0 = no limit)', static fn (TenantConfig $c): string => (string) $c->assistant->monthlyBudget, 'The most tokens each website may use in a month.'],
            ],
            'Text messages' => [
                'sms.provider' => ['A provider id, or `null`', static fn (TenantConfig $c): string => $text($c->sms->provider), 'The text message provider websites use unless they set their own.'],
                'sms.account' => ['Text, or `null`', static fn (TenantConfig $c): string => $text($c->sms->account), 'The provider account or key id.'],
                'sms.sender' => ['A phone number or sender name, or `null`', static fn (TenantConfig $c): string => $text($c->sms->sender), 'Who text messages come from.'],
                'sms.region' => ['A region code, or `null`', static fn (TenantConfig $c): string => $text($c->sms->region), 'The provider region, for providers that have one.'],
                'sms.site_providers' => ['`true` or `false`', static fn (TenantConfig $c): string => $bool($c->sms->siteProviders), 'Whether websites may set up their own provider.'],
                'sms.require_for_existing' => ['`true` or `false`', static fn (TenantConfig $c): string => $bool($c->sms->requireForExisting), 'Whether people who already have an account must add a mobile number when a website asks for one.'],
                'sms.monthly_budget' => ['Message parts, 0 or more (0 = no limit)', static fn (TenantConfig $c): string => (string) $c->sms->monthlyBudget, 'The most message parts each website may send in a month.'],
                'sms.reserved_for_codes' => ['Message parts, below `sms.monthly_budget`', static fn (TenantConfig $c): string => (string) $c->sms->reservedForCodes, 'The part of the budget kept for sign-in and confirmation codes.'],
                'sms.daily_cap' => ['Message parts, 0 or more', static fn (TenantConfig $c): string => (string) $c->sms->dailyCap, 'The most message parts each website may send in a day (until midnight UTC).'],
                'sms.countries' => ['A list of country codes such as `GB`, or `null` for every country', static fn (TenantConfig $c): string => $c->sms->countries === null ? 'Every country' : implode(', ', $c->sms->countries), 'The countries text messages may be sent to.'],
            ],
            'Privacy' => [
                'privacy.erasure_grace_days' => ['Days, from 0 to 30', static fn (TenantConfig $c): string => (string) $c->erasureGraceDays, 'How long a deleted account waits before it is erased, so it can still be cancelled.'],
            ],
            'Page and read caches' => [
                'cache.enabled' => ['`true` or `false`', static fn (TenantConfig $c): string => $bool($c->cache->enabled), 'Whether pages are kept ready for visitors.'],
                'cache.store' => ['`files`, `database` or `redis`', static fn (TenantConfig $c): string => '`' . $c->cache->store . '`', 'Where caches are kept. Without a value it follows `session.store` (`files` or `redis`), else `database`.'],
                'cache.ttl' => [sprintf('Seconds, from %d to %d', TenantCache::MIN_TTL, TenantCache::MAX_TTL), static fn (TenantConfig $c): string => (string) $c->cache->ttl, 'How long a page stays ready before it is made again.'],
                'cache.shared_max_age' => [sprintf('Seconds, from 0 to %d', TenantCache::MAX_SHARED_MAX_AGE), static fn (TenantConfig $c): string => (string) $c->cache->sharedMaxAge, 'How long a network that delivers the pages (a CDN) may keep them. 0 keeps pages out of shared caches.'],
            ],
        ];
        foreach (array_keys(TenantSms::LIMITS) as $limit) {
            $sections['Text messages']['sms.limits.' . $limit] = [
                'A whole number, at least 1',
                static fn (TenantConfig $c): string => (string) ($c->sms->limits[$limit] ?? ''),
                $limit === 'lookups_per_day' ? 'Phone number checks a website may make in a day.' : sprintf('Codes or messages an hour, %s.', str_replace('_', ' ', $limit)),
            ];
        }
        foreach (TenantRetention::LIMITS as $kind => $limit) {
            $sections['Privacy']['privacy.retention.' . $kind] = [
                sprintf('A whole number from %d to %d, or `[\'default\' => …, \'min\' => …, \'max\' => …]`', $limit['min'], $limit['max']),
                static fn (TenantConfig $c): string => (string) ($c->retention->limits[$kind]['default'] ?? ''),
                sprintf('How long %s are kept (in %s); websites choose within the min and max.', str_replace(['_months', '_days', '_'], ['', '', ' '], $kind), str_ends_with($kind, '_months') ? 'months' : 'days'),
            ];
        }

        return $sections;
    }

    /**
     * Fails when a listed key isn't read, or the code reads a key that isn't listed.
     */
    private function check(): void
    {
        $listed = [];
        foreach (self::sections() as $settings) {
            $listed = [...$listed, ...array_keys($settings)];
        }

        foreach ($listed as $key) {
            if (!self::refused($key)) {
                throw new ReferenceException(sprintf('The tenant setting "%s" is listed in tools/docs-reference/TenantSettings.php, but SightPress accepts any value for it: is it still read?', $key));
            }
        }

        $code = '';
        foreach (self::SOURCES as $source) {
            $code .= (string) file_get_contents($this->root . '/' . $source);
        }
        preg_match_all('/Tenant setting "([a-z0-9_.%]+)"/', $code, $named);
        preg_match_all('/(?:section\(\$(?:config|privacy), |\$config\[|string\(\$config, )\'([a-z_]+)\'/', $code, $sections);
        foreach ([...$named[1], ...$sections[1]] as $name) {
            // A value's own parts ("privacy.retention.%s.%s" or ".default") belong to the listed key above them.
            $name = preg_replace('/(?<=.)(\.%s|\.default|\.min|\.max)+$/', '', $name) ?? $name;
            $pattern = '/^' . str_replace('%s', '[a-z0-9_]+', preg_quote($name, '/')) . '(\..+)?$/';
            $part = array_filter($listed, static fn (string $key): bool => str_starts_with($name, $key . '.'));
            if (preg_grep($pattern, $listed) === [] && $part === []) {
                throw new ReferenceException(sprintf('The code reads the tenant setting "%s", but tools/docs-reference/TenantSettings.php doesn\'t list it.', $name));
            }
        }
    }

    /**
     * Whether SightPress refuses a wrong value for the key.
     */
    private static function refused(string $key): bool
    {
        foreach ([[['not a valid value']], 'not a valid value'] as $wrong) {
            $value = $wrong;
            foreach (array_reverse(explode('.', $key)) as $part) {
                $value = [$part => $value];
            }

            try {
                TenantConfig::fromArray($value, self::PROJECT, ['APP_ENV' => 'production'], false);
            } catch (Throwable) {
                return true;
            }
        }

        return false;
    }
}
