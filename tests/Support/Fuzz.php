<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeded random input for the fuzz tests (H-1.3). One seed per run, picked at random unless
 * `SIGHTPRESS_FUZZ_SEED` names one; each case gets its own generator from the seed and its number, so a failing case
 * can be run again alone. Data providers put the seed in the data set's name, which PHPUnit prints on failure.
 * `SIGHTPRESS_FUZZ_ITERATIONS` sets how many random cases each test makes (the weekly run uses many more).
 */
final class Fuzz
{
    public const string SEED = 'SIGHTPRESS_FUZZ_SEED';

    public const string ITERATIONS = 'SIGHTPRESS_FUZZ_ITERATIONS';

    /** Characters a hostile file name or header is made of. */
    private const array PIECES = [
        '../', '..\\', '/', '\\', "\0", "\r\n", "\n", "\r", "\u{202E}", "\u{200F}", "\u{FEFF}", '%00', '%2e%2e%2f', '.php', '.html', '.svg',
        '.jpg', '.', ' ', ',', ';', '"', "'", '<script>', '${', '{{', '&amp;', 'é', '日本', '🙂', "\x80", "\xC3", "\xFF\xFE", 'A', 'report',
    ];

    private static ?int $seed = null;

    public static function seed(): int
    {
        if (self::$seed === null) {
            $given = getenv(self::SEED);
            self::$seed = is_string($given) && preg_match('/^\d{1,19}$/', $given) === 1 && (int) $given > 0 ? (int) $given : random_int(1, PHP_INT_MAX >> 1);
        }

        return self::$seed;
    }

    /**
     * @return positive-int
     */
    public static function iterations(int $default): int
    {
        $given = getenv(self::ITERATIONS);

        return max(1, is_string($given) && ctype_digit($given) ? (int) $given : $default);
    }

    /**
     * Data sets for a data provider: one per random case, named with the seed.
     *
     * @return iterable<string, array{int}>
     */
    public static function cases(int $default): iterable
    {
        $seed = self::seed();
        for ($case = 1; $case <= self::iterations($default); ++$case) {
            yield sprintf('random case %d (%s=%d)', $case, self::SEED, $seed) => [$case];
        }
    }

    public static function random(int $case): Randomizer
    {
        return new Randomizer(new Mt19937((self::seed() + $case) & 0x7FFFFFFF));
    }

    /**
     * A hostile file name: folders, NUL, line breaks, direction marks, double extensions, bytes that aren't UTF-8.
     */
    public static function fileName(Randomizer $random): string
    {
        $name = '';
        for ($i = $random->getInt(1, 12); $i > 0; --$i) {
            $name .= self::PIECES[$random->getInt(0, count(self::PIECES) - 1)];
        }
        if ($random->getInt(0, 9) === 0) {
            $name .= str_repeat('x', $random->getInt(200, 5000));
        }

        return $name . ['.jpg', '.png', '.pdf', '.txt', '.php', '.svg', '', '.html'][$random->getInt(0, 7)];
    }

    /**
     * Any bytes, sometimes a long run of them.
     */
    public static function bytes(Randomizer $random, int $max = 64): string
    {
        $length = $random->getInt(0, $max);

        return $length === 0 ? '' : $random->getBytes($length);
    }

    /**
     * Text a header might carry: numbers, signs, spaces, words, line breaks.
     */
    public static function headerValue(Randomizer $random): string
    {
        return match ($random->getInt(0, 9)) {
            0 => (string) $random->getInt(PHP_INT_MIN, PHP_INT_MAX),
            1 => '-' . $random->getInt(0, 1_000_000),
            2 => str_repeat('9', $random->getInt(18, 40)),
            3 => ' ' . $random->getInt(0, 100) . ' ',
            4 => '0x' . dechex($random->getInt(0, 1_000_000)),
            5 => $random->getInt(0, 1000) . '.5',
            6 => '1e' . $random->getInt(1, 30),
            7 => "1\r\nX-Injected: 1",
            8 => '',
            default => self::fileName($random),
        };
    }
}
