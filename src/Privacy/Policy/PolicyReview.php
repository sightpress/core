<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Message;

/**
 * Whether the Privacy Policy still says what the site does (GD-5): the facts when someone last wrote or checked it are
 * kept as hashes, with their names, and compared with those of now. The page itself is the owner's and never changes
 * by itself.
 */
final readonly class PolicyReview
{
    public const string SETTING = 'privacy.policy_facts';

    public function __construct(
        private SiteSettings $settings,
        private PolicyFacts $facts,
    ) {
    }

    /**
     * Remembers the facts of now as those the policy states.
     */
    public function accept(): void
    {
        $facts = array_map(static fn (array $fact): array => [$fact[0], self::hash($fact[1])], $this->facts->all());
        $this->settings->set(self::SETTING, (string) json_encode($facts));
    }

    /**
     * Whether someone has written or checked the policy with this version of SightPress.
     */
    public function wasAccepted(): bool
    {
        return $this->accepted() !== null;
    }

    /**
     * @return list<Message> what changed since then, in plain words
     */
    public function changes(): array
    {
        $accepted = $this->accepted();
        if ($accepted === null) {
            return [new Message('The Privacy Policy hasn’t been compared with what this site keeps yet.')];
        }
        $changes = [];
        $now = $this->facts->all();
        foreach ($now as $key => [$name, $value]) {
            if (!isset($accepted[$key])) {
                $changes[] = new Message('New: {what}', ['what' => new Message($name)]);
            } elseif (!hash_equals(self::hash($value), $accepted[$key][1])) {
                $changes[] = new Message('Changed: {what}', ['what' => new Message($name)]);
            }
        }
        foreach (array_diff_key($accepted, $now) as [$name]) {
            $changes[] = new Message('No longer there: {what}', ['what' => new Message($name)]);
        }

        return $changes;
    }

    /**
     * @return array<string, array{non-empty-string, string}>|null
     */
    private function accepted(): ?array
    {
        $stored = json_decode($this->settings->get(self::SETTING) ?? '', true);
        if (!is_array($stored)) {
            return null;
        }
        $facts = [];
        foreach ($stored as $key => $fact) {
            if (is_string($key) && is_array($fact) && is_string($fact[0] ?? null) && $fact[0] !== '' && is_string($fact[1] ?? null)) {
                $facts[$key] = [$fact[0], $fact[1]];
            }
        }

        return $facts;
    }

    private static function hash(string $value): string
    {
        return substr(hash('sha256', $value), 0, 16);
    }
}
