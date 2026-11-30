<?php

declare(strict_types=1);

namespace SightPress\Core\Auth\Contract;

/**
 * The age people must say they have reached when they make their own account (GD-7, D48): off unless the site turns
 * it on. Their answer isn't stored.
 */
final class AgeConfirmation
{
    /** The age, or nothing while nobody is asked. */
    public const string SETTING = 'people.minimum_age';

    /** The age in the UK; countries of the EU chose ages from 13 to 16. */
    public const int DEFAULT = 13;

    public const int MIN = 13;

    public const int MAX = 21;

    /**
     * The age people must confirm, from the stored {@see SETTING}; null when nobody is asked.
     */
    public static function required(?string $stored): ?int
    {
        $age = $stored !== null && preg_match('/^\d{1,2}$/', $stored) === 1 ? (int) $stored : 0;

        return $age >= self::MIN && $age <= self::MAX ? $age : null;
    }
}
