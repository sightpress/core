<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\Upload;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Upload\EnvLimits;

#[CoversClass(EnvLimits::class)]
final class EnvLimitsTest extends TestCase
{
    public function testTakesTheDefaultsOfLimitsShWhenNothingIsSet(): void
    {
        self::assertSame([
            'upload_max_filesize' => '64M',
            'post_max_size' => '65M',
            'max_input_vars' => '5000',
            'max_file_uploads' => '20',
            'memory_limit' => '256M',
            'max_input_time' => '300',
        ], EnvLimits::fromEnvironment(['UPLOAD_MAX_SIZE' => '  '])->phpIni());
    }

    public function testThePostLimitIsTheLargerOfTheFormAndTheFilePlusOneMegabyte(): void
    {
        $limits = EnvLimits::fromEnvironment([
            'UPLOAD_MAX_SIZE' => '1G',
            'INPUT_MAX_SIZE' => '8M',
            'INPUT_MAX_VARS' => '8000',
            'MAX_FILE_UPLOADS' => '5',
            'PHP_MEMORY_LIMIT' => '512M',
            'UPLOAD_TIMEOUT' => '600',
        ]);
        self::assertSame('1025M', $limits->bodyLimit);
        self::assertSame(['1G', '8M', 8000, 5, '512M', 600], [$limits->uploadMaxSize, $limits->inputMaxSize, $limits->inputMaxVars, $limits->maxFileUploads, $limits->memoryLimit, $limits->uploadTimeout]);

        self::assertSame('100M', EnvLimits::fromEnvironment(['UPLOAD_MAX_SIZE' => '32m', 'INPUT_MAX_SIZE' => '100M'])->bodyLimit);
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('wrongValues')]
    public function testRefusesWhatLimitsShRefuses(array $environment, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        EnvLimits::fromEnvironment($environment);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function wrongValues(): iterable
    {
        yield 'size in kilobytes' => [['UPLOAD_MAX_SIZE' => '512K'], 'UPLOAD_MAX_SIZE must be a size such as 64M or 1G, not "512K".'];
        yield 'memory without unit' => [['PHP_MEMORY_LIMIT' => '256'], 'PHP_MEMORY_LIMIT must be a size such as 64M or 1G, not "256".'];
        yield 'fields not a number' => [['INPUT_MAX_VARS' => 'many'], 'INPUT_MAX_VARS must be a whole number, not "many".'];
        yield 'negative timeout' => [['UPLOAD_TIMEOUT' => '-1'], 'UPLOAD_TIMEOUT must be a whole number, not "-1".'];
    }
}
