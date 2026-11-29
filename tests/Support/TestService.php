<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A server some integration tests need (MinIO, Redis), named by an environment variable. Without it those tests are
 * skipped, so the suite runs on any machine. CI sets SIGHTPRESS_TEST_REQUIRE_SERVICES=1, which makes a missing server
 * a failure there: a test that never runs can't pass.
 */
final class TestService
{
    public const string REQUIRE = 'SIGHTPRESS_TEST_REQUIRE_SERVICES';

    public static function address(string $variable, bool $usable = true): string
    {
        $address = (string) getenv($variable);
        if ($address !== '' && $usable) {
            return $address;
        }
        $message = $address === ''
            ? sprintf('Set %s to run this test.', $variable)
            : sprintf('%s is set, but PHP lacks the extension this test needs.', $variable);
        if (getenv(self::REQUIRE) === '1') {
            Assert::fail($message);
        }
        Assert::markTestSkipped($message);
    }
}
