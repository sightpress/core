<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Media\Fuzz;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Random\Randomizer;
use SightPress\Core\Media\Upload\UploadSessions;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Fuzz;
use SightPress\Core\Tests\Support\MediaFixture;
use SightPress\Core\Tests\Support\UploadFuzzSite;

/**
 * Hostile tus requests to `/admin/media/uploads` through the whole kernel (H-1.3): bad offsets and lengths, header
 * injection in `Upload-Metadata`, parts past the end, parts sent at the same time, another person's upload and an
 * upload that has ended. Fixed cases first, then random ones from a seed ({@see Fuzz}).
 */
#[CoversNothing]
#[Group('fuzz')]
final class TusUploadFuzzTest extends TestCase
{
    private const string PATH = '/admin/media/uploads';

    private const string CSV = "name,points\nAda,10\nGrace,12\n";

    private static ?UploadFuzzSite $site = null;

    private UploadFuzzSite $fuzz;

    public static function tearDownAfterClass(): void
    {
        self::$site?->remove();
        self::$site = null;
    }

    protected function setUp(): void
    {
        $this->fuzz = self::$site ??= new UploadFuzzSite('tus-fuzz');
        $this->fuzz->reset();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function creations(): iterable
    {
        $name = 'filename ' . base64_encode('points.csv') . ',filetype ' . base64_encode('text/csv');
        foreach (['-1', '0', '-0', 'abc', '1e9', '0x10', ' 28', '28 ', '1.5', '99999999999999999999', '9223372036854775807', (string) (8 * 1024 ** 4), ''] as $length) {
            yield 'Upload-Length ' . json_encode($length) => [['Upload-Length' => $length, 'Upload-Metadata' => $name]];
        }
        $metadata = [
            'line break and a header' => 'points.csv' . "\r\nSet-Cookie: stolen=1\r\n",
            'bare line feeds' => "points\n.csv",
            'NUL' => "points.csv\0.php",
            'right-to-left override' => "points\u{202E}vsc.php",
            'folders' => '../../../../etc/points.csv',
            'Windows folders' => '..\\..\\points.csv',
            'not UTF-8' => "points\xC3\x28\xFF.csv",
            'huge' => str_repeat('a', 300_000) . '.csv',
            'huge, many bytes a character' => str_repeat('🙂', 100_000) . '.csv',
            'only control characters' => "\x01\x02\x7F",
            'empty' => '',
        ];
        foreach ($metadata as $what => $file) {
            yield 'file name: ' . $what => [['Upload-Length' => '28', 'Upload-Metadata' => 'filename ' . base64_encode($file) . ',filetype ' . base64_encode('text/csv')]];
        }
        yield 'metadata not base64' => [['Upload-Length' => '28', 'Upload-Metadata' => 'filename ***,filetype %%%']];
        yield 'metadata, a thousand pairs' => [['Upload-Length' => '28', 'Upload-Metadata' => implode(',', array_fill(0, 1000, 'filename ' . base64_encode('points.csv')))]];
        yield 'metadata, a huge type' => [['Upload-Length' => '28', 'Upload-Metadata' => 'filename ' . base64_encode('points.csv') . ',filetype ' . base64_encode(str_repeat('text/csv;', 50_000))]];
        yield 'metadata, a type that lies' => [['Upload-Length' => '28', 'Upload-Metadata' => 'filename ' . base64_encode('points.png') . ',filetype ' . base64_encode('image/png')]];
        yield 'no Tus-Resumable' => [['Upload-Length' => '28', 'Upload-Metadata' => $name, 'Tus-Resumable' => '']];
        yield 'an old Tus-Resumable' => [['Upload-Length' => '28', 'Upload-Metadata' => $name, 'Tus-Resumable' => '0.2.2']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('creations')]
    public function testAHostileStartIsRefusedPlainly(array $headers): void
    {
        $case = (string) json_encode(array_map(static fn (string $value): string => substr($value, 0, 80), $headers), JSON_INVALID_UTF8_SUBSTITUTE);
        $response = $this->fuzz->send($this->fuzz->cleo, 'POST', self::PATH, $headers + ['Tus-Resumable' => '1.0.0']);

        $this->fuzz->assertAnswered($response, $this->fuzz->cleo, $case);
        if ($response->getStatusCode() === 201) {
            $sent = $this->patch($this->fuzz->cleo, $response->getHeaderLine('Location'), 0, self::CSV);
            $this->fuzz->assertAnswered($sent, $this->fuzz->cleo, $case);
            $name = $this->fuzz->connection()->fetchOne('SELECT original_name FROM media');
            self::assertIsString($name, $case);
            self::assertDoesNotMatchRegularExpression('#[\x00-\x1F\x7F/\\\\]|\x{202E}#u', $name, $case);
            self::assertLessThanOrEqual(255, mb_strlen($name), $case);
        }
        foreach ($this->fuzz->connection()->fetchFirstColumn('SELECT file_name FROM ' . UploadSessions::TABLE) as $name) {
            self::assertIsString($name);
            // The unfinished upload keeps the name as sent, but for NUL and folders; only the cleaned name
            // ({@see \SightPress\Core\Media\FileName::original()}) reaches the library and any page.
            self::assertTrue(mb_check_encoding($name, 'UTF-8'), $case);
            self::assertDoesNotMatchRegularExpression('#[\x00/\\\\]#', $name, $case);
            self::assertLessThanOrEqual(255, mb_strlen($name), $case);
        }
        $this->fuzz->assertNothingWrittenOutside($case);
        $this->fuzz->assertNothingReachable($case);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function parts(): iterable
    {
        $part = ['Content-Type' => 'application/offset+octet-stream'];
        foreach (['-1', '1', '28', '29', '1000000000000000000', 'abc', '', ' 0', '0x0', '1e0'] as $offset) {
            yield 'Upload-Offset ' . json_encode($offset) => [$part + ['Upload-Offset' => $offset], self::CSV];
        }
        yield 'past the declared length' => [$part + ['Upload-Offset' => '0'], self::CSV . str_repeat('Ada,10' . "\n", 100)];
        yield 'one byte past the declared length' => [$part + ['Upload-Offset' => '0'], self::CSV . "\n"];
        yield 'Content-Length smaller than the part' => [$part + ['Upload-Offset' => '0', 'Content-Length' => '5'], self::CSV];
        yield 'Content-Length larger than the part' => [$part + ['Upload-Offset' => '0', 'Content-Length' => '5000'], self::CSV];
        yield 'Content-Length negative' => [$part + ['Upload-Offset' => '0', 'Content-Length' => '-28'], self::CSV];
        yield 'not a file part' => [['Content-Type' => 'text/html', 'Upload-Offset' => '0'], self::CSV];
        yield 'no type' => [['Upload-Offset' => '0'], self::CSV];
        yield 'checksum of another part' => [$part + ['Upload-Offset' => '0', 'Upload-Checksum' => 'sha256 ' . base64_encode(hash('sha256', 'other', true))], self::CSV];
        yield 'checksum not base64' => [$part + ['Upload-Offset' => '0', 'Upload-Checksum' => 'sha256 ***'], self::CSV];
        yield 'checksum, another algorithm' => [$part + ['Upload-Offset' => '0', 'Upload-Checksum' => 'md5 ' . base64_encode(md5(self::CSV, true))], self::CSV];
        yield 'checksum, no value' => [$part + ['Upload-Offset' => '0', 'Upload-Checksum' => 'sha256'], self::CSV];
        yield 'an HTML page' => [$part + ['Upload-Offset' => '0'], str_pad('<script>alert(1)</script>', 28)];
        yield 'an SVG' => [$part + ['Upload-Offset' => '0'], str_pad('<svg onload="alert(1)"/>', 28)];
        yield 'PHP' => [$part + ['Upload-Offset' => '0'], str_pad('<?php system($_GET[1]);', 28)];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('parts')]
    public function testAHostilePartIsRefusedAndNothingHalfWrittenStays(array $headers, string $body): void
    {
        $case = json_encode($headers) . ' ' . strlen($body) . ' bytes';
        $url = $this->start($this->fuzz->cleo, strlen(self::CSV));

        $response = $this->fuzz->send($this->fuzz->cleo, 'PATCH', $url, $headers + ['Tus-Resumable' => '1.0.0'], $body);

        $this->fuzz->assertAnswered($response, $this->fuzz->cleo, $case);
        $this->assertPartsMatchTheirSessions($case);
        $this->fuzz->assertNothingWrittenOutside($case);
        $this->fuzz->assertNothingReachable($case);
    }

    public function testAnotherPersonsUploadLooksLikeNoUploadAtAll(): void
    {
        $url = $this->start($this->fuzz->cleo, strlen(self::CSV));
        $this->patch($this->fuzz->cleo, $url, 0, substr(self::CSV, 0, 10));

        foreach ([$this->fuzz->dana, $this->fuzz->max, $this->fuzz->guest] as $who) {
            // Someone signed out is sent to sign in first.
            $refusals = $who === $this->fuzz->guest ? [303, 403, 404] : [403, 404];
            foreach (['HEAD', 'PATCH', 'DELETE'] as $method) {
                $response = $method === 'PATCH'
                    ? $this->patch($who, $url, 10, substr(self::CSV, 10))
                    : $this->fuzz->send($who, $method, $url, ['Tus-Resumable' => '1.0.0']);
                self::assertContains($response->getStatusCode(), $refusals, $method);
                self::assertSame('', $response->getHeaderLine('Upload-Offset'), $method);
                $this->fuzz->assertAnswered($response, $who, $method);
            }
            // The same id through the address for direct uploads.
            $direct = $this->fuzz->send($who, 'GET', str_replace(self::PATH, '/admin/media/direct', $url));
            self::assertContains($direct->getStatusCode(), $refusals);
        }

        $status = $this->fuzz->send($this->fuzz->cleo, 'HEAD', $url, ['Tus-Resumable' => '1.0.0']);
        self::assertSame('10', $status->getHeaderLine('Upload-Offset'), 'the owner’s upload is untouched');
        $this->fuzz->assertNothingWrittenOutside('another person');
    }

    public function testPartsSentAtTheSameTimeNeverMixUp(): void
    {
        $url = $this->start($this->fuzz->cleo, strlen(self::CSV));
        $file = $this->fuzz->parts()[0] ?? $this->partPath($url);
        $lock = fopen($file, 'c+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX)); // another request is writing a part

        try {
            $second = $this->patch($this->fuzz->cleo, $url, 0, self::CSV);
            self::assertSame(409, $second->getStatusCode());
            $this->fuzz->assertAnswered($second, $this->fuzz->cleo, 'while another part is written');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        // Two parts for the same offset, one after the other: only the first is kept.
        $first = $this->patch($this->fuzz->cleo, $url, 0, substr(self::CSV, 0, 10));
        $again = $this->patch($this->fuzz->cleo, $url, 0, 'XXXXXXXXXX');
        self::assertSame([204, 409], [$first->getStatusCode(), $again->getStatusCode()]);
        $this->patch($this->fuzz->cleo, $url, 10, substr(self::CSV, 10));
        $checksum = $this->fuzz->connection()->fetchOne('SELECT checksum FROM media');
        self::assertSame(hash('sha256', self::CSV), $checksum);
    }

    public function testAnUploadThatEndedTakesNoMoreParts(): void
    {
        $url = $this->start($this->fuzz->cleo, strlen(self::CSV));
        $done = $this->patch($this->fuzz->cleo, $url, 0, self::CSV);
        self::assertSame(204, $done->getStatusCode());
        self::assertMatchesRegularExpression('#^/admin/media/\d+$#', $done->getHeaderLine('X-Media-Location'));

        foreach ([0, strlen(self::CSV), strlen(self::CSV) + 1] as $offset) {
            $again = $this->patch($this->fuzz->cleo, $url, $offset, 'more');
            self::assertContains($again->getStatusCode(), [404, 409, 410], (string) $offset);
            $this->fuzz->assertAnswered($again, $this->fuzz->cleo, 'patched again at ' . $offset);
        }
        self::assertSame(1, $this->fuzz->count('media'));
        self::assertSame([], $this->fuzz->parts());

        // Refused at the end: the session is gone, so further parts find nothing.
        $refused = $this->start($this->fuzz->cleo, 28);
        $this->patch($this->fuzz->cleo, $refused, 0, str_pad('<script>alert(1)</script>', 28));
        self::assertSame(404, $this->patch($this->fuzz->cleo, $refused, 0, self::CSV)->getStatusCode());
        // Cancelled: the same.
        $cancelled = $this->start($this->fuzz->cleo, 28);
        $this->fuzz->send($this->fuzz->cleo, 'DELETE', $cancelled, ['Tus-Resumable' => '1.0.0']);
        self::assertSame(404, $this->patch($this->fuzz->cleo, $cancelled, 0, self::CSV)->getStatusCode());
        self::assertSame([], $this->fuzz->parts());
        $this->fuzz->assertNothingWrittenOutside('ended');
        $this->fuzz->assertNothingReachable('ended');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function randomCases(): iterable
    {
        return Fuzz::cases(8);
    }

    /**
     * A random mix of starts, parts, status checks and cancels, by the owner and by someone else, with hostile values
     * among the good ones.
     */
    #[DataProvider('randomCases')]
    public function testRandomRequestsKeepEveryRule(int $number): void
    {
        $random = Fuzz::random($number);
        $content = self::content($random);
        $length = $random->getInt(0, 3) === 0 ? Fuzz::headerValue($random) : (string) strlen($content);
        $metadata = 'filename ' . base64_encode(Fuzz::fileName($random)) . ',filetype ' . base64_encode(['text/csv', 'image/png', 'application/pdf', 'image/svg+xml', 'text/html', ''][$random->getInt(0, 5)]);
        if ($random->getInt(0, 4) === 0) {
            $metadata = Fuzz::headerValue($random);
        }

        $created = $this->fuzz->send($this->fuzz->cleo, 'POST', self::PATH, ['Tus-Resumable' => '1.0.0', 'Upload-Length' => $length, 'Upload-Metadata' => $metadata]);
        $this->fuzz->assertAnswered($created, $this->fuzz->cleo, 'start');
        $url = $created->getStatusCode() === 201 ? $created->getHeaderLine('Location') : self::PATH . '/' . bin2hex($random->getBytes(16));
        $offset = 0;
        for ($step = $random->getInt(1, 8); $step > 0; --$step) {
            $who = $random->getInt(0, 5) === 0 ? $this->fuzz->dana : $this->fuzz->cleo;
            $response = match ($random->getInt(0, 9)) {
                0 => $this->fuzz->send($who, 'HEAD', $url, ['Tus-Resumable' => '1.0.0']),
                1 => $this->fuzz->send($who, 'DELETE', $url, ['Tus-Resumable' => '1.0.0']),
                default => $this->randomPatch($random, $who, $url, $offset, $content),
            };
            $this->fuzz->assertAnswered($response, $who, 'step ' . $step);
            if ($response->getStatusCode() === 204 && $response->hasHeader('Upload-Offset')) {
                $offset = (int) $response->getHeaderLine('Upload-Offset');
            }
            $this->assertPartsMatchTheirSessions('step ' . $step);
        }
        $this->fuzz->assertNothingWrittenOutside('random');
        $this->fuzz->assertNothingReachable('random');
    }

    private function randomPatch(Randomizer $random, Browser $who, string $url, int $offset, string $content): ResponseInterface
    {
        $size = $random->getInt(0, 2) === 0 ? $random->getInt(0, strlen($content) + 10) : strlen($content) - $offset;
        $body = substr($content, $offset, max(0, $size));
        if ($random->getInt(0, 5) === 0) {
            $body .= Fuzz::bytes($random);
        }
        $headers = ['Tus-Resumable' => '1.0.0', 'Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => (string) $offset];
        if ($random->getInt(0, 4) === 0) {
            $headers['Upload-Offset'] = Fuzz::headerValue($random);
        }
        if ($random->getInt(0, 3) === 0) {
            $headers['Upload-Checksum'] = $random->getInt(0, 1) === 0 ? 'sha256 ' . base64_encode(hash('sha256', $body, true)) : Fuzz::headerValue($random);
        }
        if ($random->getInt(0, 5) === 0) {
            $headers['Content-Length'] = Fuzz::headerValue($random);
        }

        return $this->fuzz->send($who, 'PATCH', $url, $headers, $body);
    }

    /**
     * What a random upload holds: a good file or a hostile one.
     */
    private static function content(Randomizer $random): string
    {
        return match ($random->getInt(0, 5)) {
            0 => self::CSV,
            1 => MediaFixture::png(40, 30),
            2 => '<!doctype html><html><script>alert(1)</script></html>',
            3 => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><image href="https://evil.example/x.png"/></svg>',
            4 => "%PDF-1.4\n" . Fuzz::bytes($random, 400),
            default => Fuzz::bytes($random, 2000) . 'x',
        };
    }

    /**
     * Every unfinished upload's part file holds exactly the bytes its session says arrived: a refused part leaves
     * nothing behind.
     */
    private function assertPartsMatchTheirSessions(string $case): void
    {
        $received = [];
        foreach ($this->fuzz->connection()->fetchAllAssociative('SELECT id, received_bytes FROM ' . UploadSessions::TABLE . ' WHERE completed_at IS NULL') as $row) {
            $received[(string) (is_scalar($row['id']) ? $row['id'] : '')] = is_numeric($row['received_bytes']) ? (int) $row['received_bytes'] : -1;
        }
        foreach ($this->fuzz->parts() as $file) {
            $id = basename($file, '.part');
            self::assertArrayHasKey($id, $received, $case . ': a part file without an upload');
            clearstatcache(true, $file);
            self::assertSame($received[$id], filesize($file), $case);
        }
    }

    private function start(Browser $who, int $length): string
    {
        $created = $this->fuzz->send($who, 'POST', self::PATH, [
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => (string) $length,
            'Upload-Metadata' => 'filename ' . base64_encode('points.csv') . ',filetype ' . base64_encode('text/csv'),
        ]);
        self::assertSame(201, $created->getStatusCode());
        $this->fuzz->remember();

        return $created->getHeaderLine('Location');
    }

    private function patch(Browser $who, string $url, int $offset, string $body): ResponseInterface
    {
        return $this->fuzz->send($who, 'PATCH', $url, ['Tus-Resumable' => '1.0.0', 'Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => (string) $offset], $body);
    }

    private function partPath(string $url): string
    {
        return $this->fuzz->site->project->path() . '/var/uploads/' . $this->fuzz->site->site()->id . '/' . basename($url) . '.part';
    }
}
