<?php

declare(strict_types=1);

namespace SightPress\Core\Sms;

use LogicException;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Module\Sms\PhoneNumber;

/**
 * A keyed hash of a phone number (HMAC-SHA256 with the tenant's `APP_SECRET` and the site), so the log, the limits and
 * STOP replies can recognise a number without storing it. Phone numbers are few enough to guess, so a plain hash
 * would give them away. Without `APP_SECRET` no number is hashed: a fixed key would make the hashes easy to reverse.
 */
final readonly class SmsNumberHash
{
    public function __construct(private TenantConfig $config, private Site $site)
    {
    }

    public function of(PhoneNumber $number): string
    {
        $secret = $this->config->secret ?? throw new LogicException('Phone numbers can\'t be hashed without APP_SECRET: set APP_SECRET.');

        return hash_hmac('sha256', $this->site->id . '|' . $number->e164, 'sightpress-sms|' . $secret);
    }
}
