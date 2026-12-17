<?php

declare(strict_types=1);

namespace SightPress\Core\Http\Upload;

use InvalidArgumentException;

/**
 * The upload and input limits an operator sets in `.env`, read with the same defaults and rules as the skeleton's
 * `docker/limits.sh` (M-5a), so a server PHP runs without Docker gets the values Docker would give it:
 *
 *   UPLOAD_MAX_SIZE   → upload_max_filesize            INPUT_MAX_VARS   → max_input_vars
 *   INPUT_MAX_SIZE    → post_max_size is the larger    MAX_FILE_UPLOADS → max_file_uploads
 *                       of this and the file + 1M      PHP_MEMORY_LIMIT → memory_limit
 *                                                      UPLOAD_TIMEOUT   → max_input_time
 *
 * Sizes are whole megabytes or gigabytes (64M, 1G).
 */
final readonly class EnvLimits
{
    /** @var array<string, string> the variables and their defaults */
    public const array DEFAULTS = [
        'UPLOAD_MAX_SIZE' => '64M',
        'INPUT_MAX_SIZE' => '8M',
        'INPUT_MAX_VARS' => '5000',
        'MAX_FILE_UPLOADS' => '20',
        'PHP_MEMORY_LIMIT' => '256M',
        'UPLOAD_TIMEOUT' => '300',
    ];

    /**
     * @param string $bodyLimit post_max_size, and the web server's request body limit
     */
    private function __construct(
        public string $uploadMaxSize,
        public string $inputMaxSize,
        public int $inputMaxVars,
        public int $maxFileUploads,
        public string $memoryLimit,
        public int $uploadTimeout,
        public string $bodyLimit,
    ) {
    }

    /**
     * @param array<string, string> $environment the variables; a missing or empty one takes its default
     *
     * @throws InvalidArgumentException when a value isn't a size or a whole number, with the same message as limits.sh
     */
    public static function fromEnvironment(array $environment): self
    {
        $value = static fn (string $name): string => trim($environment[$name] ?? '') !== '' ? trim($environment[$name]) : self::DEFAULTS[$name];
        $upload = self::megabytes('UPLOAD_MAX_SIZE', $value('UPLOAD_MAX_SIZE'));
        $input = self::megabytes('INPUT_MAX_SIZE', $value('INPUT_MAX_SIZE'));
        self::megabytes('PHP_MEMORY_LIMIT', $value('PHP_MEMORY_LIMIT'));

        return new self(
            $value('UPLOAD_MAX_SIZE'),
            $value('INPUT_MAX_SIZE'),
            self::number('INPUT_MAX_VARS', $value('INPUT_MAX_VARS')),
            self::number('MAX_FILE_UPLOADS', $value('MAX_FILE_UPLOADS')),
            $value('PHP_MEMORY_LIMIT'),
            self::number('UPLOAD_TIMEOUT', $value('UPLOAD_TIMEOUT')),
            max($input, $upload + 1) . 'M',
        );
    }

    /**
     * The php.ini settings these limits make.
     *
     * @return array<string, string>
     */
    public function phpIni(): array
    {
        return [
            'upload_max_filesize' => $this->uploadMaxSize,
            'post_max_size' => $this->bodyLimit,
            'max_input_vars' => (string) $this->inputMaxVars,
            'max_file_uploads' => (string) $this->maxFileUploads,
            'memory_limit' => $this->memoryLimit,
            'max_input_time' => (string) $this->uploadTimeout,
        ];
    }

    private static function megabytes(string $name, string $value): int
    {
        if (preg_match('/^([0-9]+)([MmGg])$/', $value, $match) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a size such as 64M or 1G, not "%s".', $name, $value));
        }

        return strtoupper($match[2]) === 'G' ? (int) $match[1] * 1024 : (int) $match[1];
    }

    private static function number(string $name, string $value): int
    {
        if (preg_match('/^[0-9]+$/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a whole number, not "%s".', $name, $value));
        }

        return (int) $value;
    }
}
