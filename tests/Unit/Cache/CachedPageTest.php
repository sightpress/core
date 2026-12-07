<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CachedPage;

#[CoversClass(CachedPage::class)]
final class CachedPageTest extends TestCase
{
    public function testGoesInAndOutOfTheStoreUnchanged(): void
    {
        $page = new CachedPage(200, ['Content-Type' => ['text/html; charset=utf-8']], '<p nonce="' . CachedPage::NONCE . '">Hi</p>', ['page:1'], ['kind' => 'page', 'page' => 1, 'locale' => 'en-GB']);

        self::assertEquals($page, CachedPage::fromArray($page->toArray()));
    }

    public function testItsETagIsTheSameForTheSameAnswerAndChangesWithIt(): void
    {
        $page = new CachedPage(200, ['Content-Type' => ['text/html']], 'Hi');

        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $page->etag());
        self::assertSame($page->etag(), new CachedPage(200, ['Content-Type' => ['text/html']], 'Hi', ['page:2'])->etag());
        self::assertNotSame($page->etag(), new CachedPage(200, ['Content-Type' => ['text/markdown']], 'Hi')->etag());
        self::assertNotSame($page->etag(), new CachedPage(404, ['Content-Type' => ['text/html']], 'Hi')->etag());
        self::assertNotSame($page->etag(), new CachedPage(200, [], 'Hi!')->etag());
    }

    public function testAnythingElseReadsAsAMiss(): void
    {
        self::assertNull(CachedPage::fromArray('page'));
        self::assertNull(CachedPage::fromArray(['status' => '200', 'headers' => [], 'body' => '']));
        self::assertNull(CachedPage::fromArray(['status' => 200, 'headers' => 'x', 'body' => '']));
        self::assertNull(CachedPage::fromArray(['status' => 200, 'headers' => []]));
    }

    public function testLeavesOutWhatIsntAHeaderOrATag(): void
    {
        $page = CachedPage::fromArray(['status' => 301, 'headers' => ['Location' => ['/b', 3], 7 => ['x'], 'Vary' => 'Accept'], 'body' => '', 'tags' => ['page:1', 2], 'answered' => 'page']);

        self::assertNotNull($page);
        self::assertSame([['Location' => ['/b']], ['page:1'], []], [$page->headers, $page->tags, $page->answered]);
    }
}
