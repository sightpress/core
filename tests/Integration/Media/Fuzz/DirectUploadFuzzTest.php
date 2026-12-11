<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Media\Fuzz;

use Aws\S3\S3Client;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Random\Randomizer;
use SightPress\Core\Media\Upload\UploadSessions;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Fuzz;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestService;
use SightPress\Core\Tests\Support\UploadFuzzSite;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Hostile direct uploads (`/admin/media/direct`, parts sent straight to the bucket) through the whole kernel and a
 * real S3 API, MinIO in CI (H-1.3): signed part addresses replayed, expired or used for another key, part number or
 * upload; `complete` with forged ETags or missing parts; parts larger than the upload said; another person's upload.
 * Fixed cases first, then random ones from a seed ({@see Fuzz}).
 */
#[CoversNothing]
#[Group('fuzz')]
final class DirectUploadFuzzTest extends TestCase
{
    private const string PATH = '/admin/media/direct';

    private const string PREFIX = 'sites/fuzz';

    /** The start of an MP4 file, so the real type of what arrives is a video. */
    private const string MP4 = "\0\0\0\x20ftypisom\0\0\x02\0isomiso2avc1mp41";

    private static ?UploadFuzzSite $site = null;

    private static ?S3Client $client = null;

    private static string $bucket = '';

    private UploadFuzzSite $fuzz;

    private S3Client $s3;

    private HttpClientInterface $http;

    public static function tearDownAfterClass(): void
    {
        self::$site?->remove();
        self::$site = null;
        $client = self::$client;
        if ($client !== null) {
            self::emptyBucket($client);
            $client->deleteBucket(['Bucket' => self::$bucket]);
            self::$client = null;
        }
    }

    protected function setUp(): void
    {
        $endpoint = TestService::address('SIGHTPRESS_TEST_S3_ENDPOINT');
        if (self::$client === null) {
            $key = (string) getenv('SIGHTPRESS_TEST_S3_KEY');
            $secret = (string) getenv('SIGHTPRESS_TEST_S3_SECRET');
            self::$bucket = 'sp-fuzz-' . bin2hex(random_bytes(6));
            self::$client = new S3Client(['version' => '2006-03-01', 'region' => 'us-east-1', 'endpoint' => $endpoint, 'use_path_style_endpoint' => true, 'credentials' => ['key' => $key, 'secret' => $secret]]);
            self::$client->createBucket(['Bucket' => self::$bucket]);
            $box = SiteFixture::secretBox();
            self::$site = new UploadFuzzSite('direct-fuzz', ['storage' => ['adapter' => 's3', 's3' => [
                'bucket' => self::$bucket,
                'region' => 'us-east-1',
                'endpoint' => $endpoint,
                'prefix' => self::PREFIX,
                'path_style' => true,
                'access_key' => $box->encrypt($key),
                'secret_key' => $box->encrypt($secret),
            ]]]);
        }
        $this->s3 = self::$client;
        $this->fuzz = self::$site ?? throw new \LogicException('No site.');
        self::emptyBucket($this->s3);
        $this->fuzz->reset();
        $this->http = HttpClient::create();
    }

    public function testAnotherPersonsUploadLooksLikeNoUploadAtAll(): void
    {
        $id = $this->start($this->fuzz->cleo, 1024);
        $urls = $this->sign($this->fuzz->cleo, $id, [1]);

        foreach ([$this->fuzz->dana, $this->fuzz->max, $this->fuzz->guest] as $who) {
            $refusals = $who === $this->fuzz->guest ? [303, 403, 404] : [403, 404];
            foreach ([['GET', '', null], ['POST', '/urls', ['parts' => [1]]], ['POST', '/complete', ['parts' => [1 => 'x']]], ['DELETE', '', null]] as [$method, $end, $data]) {
                $response = $this->api($who, $method, self::PATH . '/' . $id . $end, $data);
                self::assertContains($response->getStatusCode(), $refusals, $method . $end);
                self::assertStringNotContainsString('X-Amz', (string) $response->getBody(), $method . $end);
                $this->fuzz->assertAnswered($response, $who, $method . $end);
            }
            // The same id through the address for tus uploads.
            $tus = $this->fuzz->send($who, 'HEAD', '/admin/media/uploads/' . $id, ['Tus-Resumable' => '1.0.0']);
            self::assertContains($tus->getStatusCode(), $refusals);
        }

        self::assertSame(200, $this->put($urls[1], self::MP4 . str_repeat('x', 1024 - strlen(self::MP4)))['status'], 'the owner’s upload is untouched');
        $this->fuzz->assertNothingWrittenOutside('another person');
        $this->assertBucketKeepsItsRules('another person');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function starts(): iterable
    {
        $start = static fn (mixed $size, mixed $name = 'talk.mp4', mixed $type = 'video/mp4'): string => (string) json_encode(['size' => $size, 'name' => $name, 'type' => $type], JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (['negative' => -1, 'zero' => 0, 'huge' => PHP_INT_MAX, 'over the limit' => 9 * 1024 ** 4, 'text' => '1024', 'a fraction' => 1.5, 'missing' => null] as $what => $size) {
            yield 'size: ' . $what => [$start($size)];
        }
        foreach ([
            'folders' => '../../../../' . self::PREFIX . '/media/evil.mp4',
            'NUL' => "talk.mp4\0.html",
            'right-to-left override' => "talk\u{202E}4pm.html",
            'line breaks' => "talk\r\nX-Amz-Acl: public-read.mp4",
            'huge' => str_repeat('a', 300_000) . '.mp4',
            'empty' => '',
            'not text' => ['talk.mp4'],
        ] as $what => $name) {
            yield 'name: ' . $what => [$start(1024, $name)];
        }
        yield 'type: SVG' => [$start(1024, 'logo.svg', 'image/svg+xml')];
        yield 'type: page' => [$start(1024, 'page.html', 'text/html')];
        yield 'type: lies' => [$start(1024, 'page.html', 'video/mp4')];
        yield 'type: huge' => [$start(1024, 'talk.mp4', str_repeat('video/mp4;', 100_000))];
        yield 'not JSON' => ['size=1024&name=talk.mp4'];
        yield 'JSON, nested deeply' => [str_repeat('[', 5000) . str_repeat(']', 5000)];
        yield 'JSON, a list' => ['[1024, "talk.mp4", "video/mp4"]'];
        yield 'JSON, null' => ['null'];
        yield 'JSON, over 1 MB' => [$start(1024, str_repeat('a', 1024 * 1024 + 10))];
        yield 'empty' => [''];
    }

    #[DataProvider('starts')]
    public function testAHostileStartIsRefusedPlainly(string $body): void
    {
        $case = substr($body, 0, 100);

        $response = $this->fuzz->send($this->fuzz->cleo, 'POST', self::PATH, ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $body);

        $this->fuzz->assertAnswered($response, $this->fuzz->cleo, $case);
        foreach ($this->fuzz->connection()->fetchFirstColumn('SELECT file_name FROM ' . UploadSessions::TABLE) as $name) {
            self::assertIsString($name);
            self::assertTrue(mb_check_encoding($name, 'UTF-8'), $case);
            self::assertDoesNotMatchRegularExpression('#[\x00/\\\\]#', $name, $case);
            self::assertLessThanOrEqual(255, mb_strlen($name), $case);
        }
        $this->fuzz->assertNothingWrittenOutside($case);
        $this->assertBucketKeepsItsRules($case);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function partLists(): iterable
    {
        foreach (['zero' => [0], 'negative' => [-1], 'past the last part' => [2], 'past the most parts' => [10_000], 'too many at once' => range(1, 21), 'text' => ['1'], 'a fraction' => [1.5], 'not a list' => ['a' => 1], 'none' => [], 'not an array' => 1, 'huge' => [PHP_INT_MAX]] as $what => $parts) {
            yield $what => [$parts];
        }
    }

    #[DataProvider('partLists')]
    public function testAddressesAreSignedOnlyForTheUploadsParts(mixed $parts): void
    {
        $id = $this->start($this->fuzz->cleo, 1024);

        $response = $this->api($this->fuzz->cleo, 'POST', self::PATH . '/' . $id . '/urls', ['parts' => $parts]);

        self::assertContains($response->getStatusCode(), [400], (string) json_encode($parts));
        self::assertStringNotContainsString('X-Amz', (string) $response->getBody());
        $this->fuzz->assertAnswered($response, $this->fuzz->cleo, (string) json_encode($parts));
    }

    /**
     * A signed address fits one part number of one upload, for 15 minutes, and only for `PUT`.
     */
    public function testASignedAddressFitsOnlyItsPart(): void
    {
        $id = $this->start($this->fuzz->cleo, 1024);
        $other = $this->start($this->fuzz->cleo, 1024, 'other.mp4');
        $url = $this->sign($this->fuzz->cleo, $id, [1])[1];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('900', $query['X-Amz-Expires'] ?? null, 'signed for 15 minutes');
        $body = self::MP4 . str_repeat('x', 1024 - strlen(self::MP4));
        $otherRemote = $this->remoteId($other);

        $forged = [
            'another part number' => str_replace('partNumber=1', 'partNumber=2', $url),
            'another upload' => (string) preg_replace('/uploadId=[^&]+/', 'uploadId=' . rawurlencode($otherRemote), $url),
            'another key' => str_replace('/incoming/' . $id, '/incoming/' . $other, $url),
            'a key outside the site' => str_replace('/' . self::PREFIX . '/incoming/' . $id, '/evil.html', $url),
            'the published folder' => str_replace('/incoming/' . $id, '/media/' . $id . '.mp4', $url),
            'a longer life' => str_replace('X-Amz-Expires=900', 'X-Amz-Expires=604800', $url),
            'no signature' => (string) preg_replace('/X-Amz-Signature=[0-9a-f]+/', 'X-Amz-Signature=' . str_repeat('0', 64), $url),
        ];
        foreach ($forged as $what => $address) {
            self::assertNotSame($url, $address, $what);
            self::assertSame(403, $this->put($address, $body)['status'], $what);
        }
        foreach (['GET', 'DELETE', 'POST'] as $method) {
            self::assertSame(403, $this->http->request($method, $url)->getStatusCode(), $method);
        }

        // An address past its lifetime: the same request, signed to end a second from now.
        $expired = (string) $this->s3->createPresignedRequest($this->s3->getCommand('UploadPart', [
            'Bucket' => self::$bucket,
            'Key' => self::PREFIX . '/incoming/' . $id,
            'UploadId' => $this->remoteId($id),
            'PartNumber' => 1,
        ]), '+1 second')->getUri();
        sleep(2);
        self::assertSame(403, $this->put($expired, $body)['status'], 'expired');

        self::assertSame([], $this->state($this->fuzz->cleo, $id)['received'] ?? null, 'no part arrived');
        self::assertSame([], $this->state($this->fuzz->cleo, $other)['received'] ?? null, 'no part arrived');
        $this->assertBucketKeepsItsRules('forged addresses');
    }

    /**
     * Sending a part again to its address replaces it while the upload is open; only the part the bucket holds
     * counts. Once the upload has ended, its addresses are worth nothing.
     */
    public function testAReplayedAddressCanOnlyReplaceItsOwnPartBeforeTheEnd(): void
    {
        $first = self::MP4 . str_repeat('a', 1024 - strlen(self::MP4));
        $second = self::MP4 . str_repeat('b', 1024 - strlen(self::MP4));
        $id = $this->start($this->fuzz->cleo, 1024);
        $url = $this->sign($this->fuzz->cleo, $id, [1])[1];
        $sent = $this->put($url, $first);
        $replayed = $this->put($url, $second);
        self::assertSame([200, 200], [$sent['status'], $replayed['status']]);

        $stale = $this->complete($this->fuzz->cleo, $id, [1 => $sent['etag']]);
        self::assertSame(409, $stale->getStatusCode(), 'the ETag of a part that was replaced');
        $this->fuzz->assertAnswered($stale, $this->fuzz->cleo, 'stale ETag');

        $done = $this->complete($this->fuzz->cleo, $id, [1 => $replayed['etag']]);
        self::assertSame(202, $done->getStatusCode());
        self::assertSame('done', $this->state($this->fuzz->cleo, $id)['state'] ?? null);
        self::assertSame(hash('sha256', $second), $this->fuzz->connection()->fetchOne('SELECT checksum FROM media'));

        self::assertSame(404, $this->put($url, $first)['status'], 'replayed after the end');
        self::assertSame(409, $this->api($this->fuzz->cleo, 'POST', self::PATH . '/' . $id . '/urls', ['parts' => [1]])->getStatusCode());
        self::assertSame(409, $this->complete($this->fuzz->cleo, $id, [1 => $replayed['etag']])->getStatusCode());
        self::assertSame(hash('sha256', $second), $this->fuzz->connection()->fetchOne('SELECT checksum FROM media'), 'the stored file is untouched');

        // Cancelled: the same.
        $cancelled = $this->start($this->fuzz->cleo, 1024, 'other.mp4');
        $address = $this->sign($this->fuzz->cleo, $cancelled, [1])[1];
        self::assertSame(204, $this->api($this->fuzz->cleo, 'DELETE', self::PATH . '/' . $cancelled)->getStatusCode());
        self::assertSame(404, $this->put($address, $first)['status'], 'replayed after a cancel');

        $this->fuzz->assertNothingWrittenOutside('replayed');
        $this->fuzz->assertNothingReachable('replayed');
        $this->assertBucketKeepsItsRules('replayed');
    }

    /**
     * `complete` joins the parts only when the bucket holds every one at its size, with the ETags the browser was
     * given.
     */
    public function testCompleteNeedsEveryPartWholeWithItsOwnETag(): void
    {
        $size = 8 * 1024 * 1024 + 100;
        $body = self::MP4 . random_bytes($size - strlen(self::MP4));
        $id = $this->start($this->fuzz->cleo, $size);
        $urls = $this->sign($this->fuzz->cleo, $id, [1, 2]);
        $part1 = substr($body, 0, 8 * 1024 * 1024);
        $part2 = substr($body, 8 * 1024 * 1024);
        $two = $this->put($urls[2], $part2)['etag'];

        $tries = [
            'a missing part' => [1 => md5('forged'), 2 => $two],
            'only the part that arrived' => [2 => $two],
            'nothing' => [],
        ];
        foreach ($tries as $what => $etags) {
            $response = $this->complete($this->fuzz->cleo, $id, $etags);
            self::assertSame(409, $response->getStatusCode(), $what);
            $this->fuzz->assertAnswered($response, $this->fuzz->cleo, $what);
        }

        // A first part larger than it should be: the bucket takes it, as S3 can't sign a size, but it never counts.
        $this->put($urls[1], $part1 . 'extra');
        self::assertSame([2 => $two], $this->received($id));
        self::assertSame(409, $this->complete($this->fuzz->cleo, $id, [1 => $this->etag($id, 1), 2 => $two])->getStatusCode(), 'an oversized part');
        // A shorter one neither.
        $this->put($urls[1], substr($part1, 0, -1));
        self::assertSame(409, $this->complete($this->fuzz->cleo, $id, [1 => $this->etag($id, 1), 2 => $two])->getStatusCode(), 'a short part');

        $one = $this->put($urls[1], $part1)['etag'];
        foreach ([
            'a forged ETag' => [1 => md5('forged'), 2 => $two],
            'the ETags swapped' => [1 => $two, 2 => $one],
            'a part that doesn’t exist' => [1 => $one, 2 => $two, 3 => $two],
            'part numbers as text' => ['1' => $one, '2' => $two, 'x' => $one],
            'quotes and spaces' => [1 => ' "' . $one . '" ', 2 => $two],
        ] as $what => $etags) {
            $response = $this->complete($this->fuzz->cleo, $id, $etags);
            if ($response->getStatusCode() === 202) {
                self::assertContains($what, ['part numbers as text', 'a part that doesn’t exist'], $what . ': only the parts the bucket holds are joined');
                break;
            }
            self::assertSame(409, $response->getStatusCode(), $what);
        }
        if ($this->state($this->fuzz->cleo, $id)['state'] === 'receiving') {
            self::assertSame(202, $this->complete($this->fuzz->cleo, $id, [1 => $one, 2 => $two])->getStatusCode());
        }

        self::assertSame('done', $this->state($this->fuzz->cleo, $id)['state'] ?? null);
        self::assertSame(hash('sha256', $body), $this->fuzz->connection()->fetchOne('SELECT checksum FROM media'));
        $this->fuzz->assertNothingWrittenOutside('complete');
        $this->fuzz->assertNothingReachable('complete');
        $this->assertBucketKeepsItsRules('complete');
    }

    /**
     * The only part of a small upload sent far larger than announced (S3 can't sign the size): never joined.
     */
    public function testAPartOverTheSizeIsNeverJoined(): void
    {
        $id = $this->start($this->fuzz->cleo, 1024);
        $url = $this->sign($this->fuzz->cleo, $id, [1])[1];
        $put = $this->put($url, self::MP4 . random_bytes(9 * 1024 * 1024));
        self::assertSame(200, $put['status']);

        self::assertSame([], $this->received($id));
        $response = $this->complete($this->fuzz->cleo, $id, [1 => $put['etag']]);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame(0, $this->fuzz->count('media'));

        self::assertSame(204, $this->api($this->fuzz->cleo, 'DELETE', self::PATH . '/' . $id)->getStatusCode());
        self::assertSame([], $this->s3->listMultipartUploads(['Bucket' => self::$bucket])['Uploads'] ?? []);
        $this->assertBucketKeepsItsRules('oversized');
    }

    /**
     * A file whose real type isn't allowed is deleted from the bucket, and the person reads why.
     */
    public function testARefusedFileLeavesNothingInTheBucket(): void
    {
        foreach (['page' => '<!doctype html><html><script>alert(1)</script></html>', 'drawing' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'program' => "MZ\x90\0" . str_repeat("\0", 60)] as $what => $body) {
            $id = $this->start($this->fuzz->cleo, strlen($body), $what . '.mp4');
            $put = $this->put($this->sign($this->fuzz->cleo, $id, [1])[1], $body);
            self::assertSame(202, $this->complete($this->fuzz->cleo, $id, [1 => $put['etag']])->getStatusCode(), $what);

            $status = $this->api($this->fuzz->cleo, 'GET', self::PATH . '/' . $id);
            self::assertSame('refused', self::json($status)['state'] ?? null, $what);
            $this->fuzz->assertPlainError((string) $this->fuzz->cleo->request('GET', '/admin/media')->getBody(), $what);
        }
        self::assertSame(0, $this->fuzz->count('media'));
        self::assertSame([], $this->s3->listObjectsV2(['Bucket' => self::$bucket, 'Prefix' => self::PREFIX . '/incoming/'])['Contents'] ?? []);
        self::assertSame([], $this->s3->listMultipartUploads(['Bucket' => self::$bucket])['Uploads'] ?? []);
        $this->fuzz->assertNothingWrittenOutside('refused');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function randomCases(): iterable
    {
        return Fuzz::cases(6);
    }

    /**
     * A random mix of starts, signing, parts sent (whole, cut, too long, to forged addresses), `complete` with right
     * and wrong ETags, status checks and cancels, by the owner and by someone else.
     */
    #[DataProvider('randomCases')]
    public function testRandomRequestsKeepEveryRule(int $number): void
    {
        $random = Fuzz::random($number);
        $content = self::content($random);
        $name = $random->getInt(0, 3) === 0 ? Fuzz::fileName($random) : 'talk.mp4';
        $started = $this->api($this->fuzz->cleo, 'POST', self::PATH, ['size' => $random->getInt(0, 5) === 0 ? $random->getInt(-10, 10) : strlen($content), 'name' => $name, 'type' => 'video/mp4']);
        $this->fuzz->assertAnswered($started, $this->fuzz->cleo, 'start');
        $given = self::json($started)['id'] ?? null;
        $id = is_string($given) ? $given : bin2hex($random->getBytes(16));
        $etags = [];
        for ($step = $random->getInt(2, 8); $step > 0; --$step) {
            $who = $random->getInt(0, 5) === 0 ? $this->fuzz->dana : $this->fuzz->cleo;
            $response = match ($random->getInt(0, 6)) {
                0 => $this->api($who, 'GET', self::PATH . '/' . $id),
                1 => $this->api($who, 'DELETE', self::PATH . '/' . $id),
                2, 3 => $this->api($who, 'POST', self::PATH . '/' . $id . '/complete', ['parts' => $random->getInt(0, 2) === 0 ? [1 => bin2hex($random->getBytes(16))] : $etags]),
                default => $this->api($who, 'POST', self::PATH . '/' . $id . '/urls', ['parts' => [$random->getInt(0, 3) === 0 ? $random->getInt(-2, 3) : 1]]),
            };
            $this->fuzz->assertAnswered($response, $who, 'step ' . $step);
            $urls = self::json($response)['urls'] ?? null;
            $url = is_array($urls) ? $urls[1] ?? null : null;
            if (is_string($url)) {
                $body = match ($random->getInt(0, 3)) {
                    0 => $content . Fuzz::bytes($random, 200),
                    1 => substr($content, 0, $random->getInt(0, strlen($content))),
                    default => $content,
                };
                $put = $this->put($random->getInt(0, 4) === 0 ? str_replace('partNumber=1', 'partNumber=' . $random->getInt(2, 9), $url) : $url, $body);
                if ($put['status'] === 200) {
                    $etags = [1 => $put['etag']];
                }
            }
        }
        $this->fuzz->assertNothingWrittenOutside('random');
        $this->fuzz->assertNothingReachable('random');
        $this->assertBucketKeepsItsRules('random');
    }

    /**
     * Everything in the bucket is inside the site's prefix and can't be read without a signature: nothing anyone
     * sends is published by the bucket itself.
     */
    private function assertBucketKeepsItsRules(string $case): void
    {
        $endpoint = rtrim((string) getenv('SIGHTPRESS_TEST_S3_ENDPOINT'), '/');
        foreach ($this->s3->getPaginator('ListObjectsV2', ['Bucket' => self::$bucket])->search('Contents[].Key') as $key) {
            self::assertIsString($key);
            self::assertStringStartsWith(self::PREFIX . '/', $key, $case);
            self::assertSame(403, $this->http->request('GET', $endpoint . '/' . self::$bucket . '/' . $key)->getStatusCode(), $case . ': ' . $key);
        }
        self::assertSame(403, $this->http->request('GET', $endpoint . '/' . self::$bucket . '?list-type=2')->getStatusCode(), $case . ': listing');
    }

    private function start(Browser $who, int $size, string $name = 'talk.mp4'): string
    {
        $response = $this->api($who, 'POST', self::PATH, ['size' => $size, 'name' => $name, 'type' => 'video/mp4']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $id = self::json($response)['id'] ?? null;
        self::assertIsString($id);
        $this->fuzz->remember();

        return $id;
    }

    /**
     * @param list<int> $numbers
     *
     * @return array<int, string>
     */
    private function sign(Browser $who, string $id, array $numbers): array
    {
        $response = $this->api($who, 'POST', self::PATH . '/' . $id . '/urls', ['parts' => $numbers]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $urls = self::json($response)['urls'] ?? null;
        self::assertIsArray($urls);

        /** @var array<int, string> $urls */
        return $urls;
    }

    /**
     * @param array<array-key, string> $etags
     */
    private function complete(Browser $who, string $id, array $etags): ResponseInterface
    {
        return $this->api($who, 'POST', self::PATH . '/' . $id . '/complete', ['parts' => (object) $etags]);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Browser $who, string $id): array
    {
        return self::json($this->api($who, 'GET', self::PATH . '/' . $id));
    }

    /**
     * @return array<mixed>
     */
    private function received(string $id): array
    {
        $received = $this->state($this->fuzz->cleo, $id)['received'] ?? null;

        return is_array($received) ? $received : [];
    }

    private function etag(string $id, int $number): string
    {
        $parts = $this->s3->listParts(['Bucket' => self::$bucket, 'Key' => self::PREFIX . '/incoming/' . $id, 'UploadId' => $this->remoteId($id)])['Parts'] ?? [];
        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && ($part['PartNumber'] ?? null) === $number && is_string($part['ETag'] ?? null)) {
                return trim($part['ETag'], '"');
            }
        }

        return '';
    }

    private function remoteId(string $id): string
    {
        $remote = $this->fuzz->connection()->fetchOne('SELECT remote_id FROM ' . UploadSessions::TABLE . ' WHERE id = ?', [$id]);

        return is_string($remote) ? $remote : '';
    }

    /**
     * @param array<mixed>|null $data
     */
    private function api(Browser $who, string $method, string $path, ?array $data = null): ResponseInterface
    {
        return $this->fuzz->send($who, $method, $path, ['Accept' => 'application/json'] + ($data === null ? [] : ['Content-Type' => 'application/json']), $data === null ? null : (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * A part sent to its signed address, as a browser does.
     *
     * @return array{status: int, etag: string}
     */
    private function put(string $url, string $body): array
    {
        $response = $this->http->request('PUT', $url, ['body' => $body, 'headers' => ['Origin' => 'http://example.org']]);

        return ['status' => $response->getStatusCode(), 'etag' => trim($response->getHeaders(false)['etag'][0] ?? '', '"')];
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true);

        /** @var array<string, mixed> */
        return is_array($data) ? $data : [];
    }

    private static function content(Randomizer $random): string
    {
        return match ($random->getInt(0, 3)) {
            0 => '<!doctype html><html><script>alert(1)</script></html>',
            1 => self::MP4 . Fuzz::bytes($random, 3000),
            default => self::MP4 . str_repeat('v', $random->getInt(1, 4000)),
        };
    }

    private static function emptyBucket(S3Client $client): void
    {
        $uploads = $client->listMultipartUploads(['Bucket' => self::$bucket])['Uploads'] ?? [];
        foreach (is_array($uploads) ? $uploads : [] as $upload) {
            if (is_array($upload) && is_string($upload['Key'] ?? null) && is_string($upload['UploadId'] ?? null)) {
                $client->abortMultipartUpload(['Bucket' => self::$bucket, 'Key' => $upload['Key'], 'UploadId' => $upload['UploadId']]);
            }
        }
        foreach ($client->getPaginator('ListObjectsV2', ['Bucket' => self::$bucket])->search('Contents[].Key') as $key) {
            if (is_string($key)) {
                $client->deleteObject(['Bucket' => self::$bucket, 'Key' => $key]);
            }
        }
    }
}
