<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use LogicException;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantConfig;

/**
 * The key of the hashes in the erasure log (stage-5 gap 7): from `PRIVACY_ERASURE_KEY`, else from `APP_SECRET`. Its id
 * is kept with every hash, so a changed key is noticed instead of matching nobody.
 */
final readonly class ErasureKey
{
    public function __construct(
        private TenantConfig $config,
        private Site $site,
    ) {
    }

    public function id(): string
    {
        return substr(hash('sha256', 'sightpress erasure key ' . $this->key()), 0, 16);
    }

    public function hash(string $email): string
    {
        return hash_hmac('sha256', $this->site->id . '|' . mb_strtolower(trim($email)), $this->key());
    }

    private function key(): string
    {
        $secret = $this->config->erasureKey ?? $this->config->secret
            ?? throw new LogicException('Deleting accounts needs APP_SECRET: set it in the environment.');

        return hash_hkdf('sha256', $secret, 32, 'sightpress erasure log');
    }
}
