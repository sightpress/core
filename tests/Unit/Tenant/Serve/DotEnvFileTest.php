<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Tenant\Serve;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tenant\Serve\DotEnvFile;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(DotEnvFile::class)]
final class DotEnvFileTest extends TestCase
{
    public function testReadsTheLinesOfDotEnvExample(): void
    {
        $directory = new TemporaryDirectory();
        try {
            $directory->write('.env', implode("\n", [
                '# Environment: production, staging, dev or test.',
                'APP_ENV=dev',
                '',
                'APP_SECRET=',
                '#SESSION_REDIS_DSN=redis://redis:6379',
                "export UPLOAD_MAX_SIZE = 128M   # larger videos\r",
                'MAILER_DSN="smtp://mailpit:1025 # not a comment"',
                "S3_REGION='eu-west-2'",
                'not a variable',
                '1BAD=x',
            ]));

            self::assertSame([
                'APP_ENV' => 'dev',
                'APP_SECRET' => '',
                'UPLOAD_MAX_SIZE' => '128M',
                'MAILER_DSN' => 'smtp://mailpit:1025 # not a comment',
                'S3_REGION' => 'eu-west-2',
            ], DotEnvFile::read($directory->path . '/.env'));
            self::assertSame([], DotEnvFile::read($directory->path . '/.env.missing'));
            self::assertSame([], DotEnvFile::read($directory->path), 'a folder is not a file');
        } finally {
            $directory->remove();
        }
    }
}
