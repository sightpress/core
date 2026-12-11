<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Media\Fuzz;

use DateTimeImmutable;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Random\Randomizer;
use SightPress\Core\Infrastructure\Privacy\ZipWriter;
use SightPress\Core\Tests\Support\Fuzz;
use SightPress\Core\Tests\Support\MediaFixture;
use SightPress\Core\Tests\Support\UploadFuzzSite;

/**
 * Hostile files sent through the library's upload form (`/admin/media/upload`) and the whole kernel (H-1.3): double
 * extensions, polyglots, SVG with script, types that lie, files that unpack to something huge, and file names with
 * folders, NUL and direction marks. Fixed cases first, then random ones from a seed ({@see Fuzz}).
 */
#[CoversNothing]
#[Group('fuzz')]
final class ClassicUploadFuzzTest extends TestCase
{
    private const string PATH = '/admin/media/upload';

    private static ?UploadFuzzSite $site = null;

    private UploadFuzzSite $fuzz;

    public static function tearDownAfterClass(): void
    {
        self::$site?->remove();
        self::$site = null;
    }

    protected function setUp(): void
    {
        $this->fuzz = self::$site ??= new UploadFuzzSite('classic-fuzz');
        $this->fuzz->reset();
    }

    /**
     * @return iterable<string, array{string, string, string, ?string}> name, contents, type the browser announces,
     *                                                                   extension it must be stored with (null: refused)
     */
    public static function files(): iterable
    {
        $jpeg = MediaFixture::jpeg(40, 30);
        $png = MediaFixture::png(40, 30);
        $html = '<!doctype html><html><body><script>alert(document.cookie)</script></body></html>';
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script></svg>';

        // Double extensions: the stored name always ends with the real type's extension.
        yield 'picture with .php before .jpg' => ['photo.php.jpg', $jpeg, 'image/jpeg', 'jpg'];
        yield 'picture with .jpg before .php' => ['photo.jpg.php', $jpeg, 'application/x-php', 'jpg'];
        yield 'picture named .html' => ['photo.html', $png, 'text/html', 'png'];
        yield 'picture named .svg' => ['photo.svg', $png, 'image/svg+xml', 'png'];
        yield 'PHP named .php.jpg' => ['shell.php.jpg', '<?php system($_GET["c"]); ?>', 'image/jpeg', null];
        yield 'PHP named .phtml' => ['shell.phtml', "<?php\nphpinfo();\n", 'image/png', null];
        yield 'server settings' => ['.htaccess', "AddType application/x-httpd-php .jpg\n", 'text/plain', 'txt'];
        yield 'user settings' => ['.user.ini', "auto_prepend_file=/etc/passwd\n", 'text/plain', 'txt'];

        // Polyglots: the picture is drawn again, so anything after it is gone; other files are served so they never run.
        yield 'JPEG with HTML after it' => ['photo.jpg', $jpeg . $html, 'image/jpeg', 'jpg'];
        yield 'JPEG with HTML in a comment' => ['photo.jpg', substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', strlen($html) + 2) . $html . substr($jpeg, 2), 'image/jpeg', 'jpg'];
        yield 'PNG with PHP after it' => ['photo.png', $png . '<?php system($_GET["c"]); ?>', 'image/png', 'png'];
        yield 'GIF header and HTML' => ['photo.gif', 'GIF89a' . $html, 'image/gif', null];
        yield 'GIF and a ZIP' => ['photo.gif', MediaFixture::gif(20, 10) . self::zip(['a.html' => $html]), 'image/gif', 'gif'];
        yield 'PDF with HTML inside' => ['report.pdf', "%PDF-1.4\n" . $html . "\n%%EOF\n", 'application/pdf', 'pdf'];
        yield 'HTML with a PDF header further down' => ['report.pdf', $html . "%PDF-1.4\n", 'application/pdf', null];

        // SVG is never taken: it can carry script and fetch other addresses.
        yield 'SVG with script' => ['logo.svg', $svg, 'image/svg+xml', null];
        yield 'SVG with an outside picture' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="https://evil.example/track.png"/></svg>', 'image/svg+xml', null];
        yield 'SVG with an outside entity' => ['logo.svg', '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>', 'image/svg+xml', null];
        yield 'SVG named .png' => ['logo.png', $svg, 'image/png', null];
        yield 'SVG without its XML start, named .txt' => ['logo.txt', "  \n" . $svg, 'text/plain', null];

        // Types that lie.
        yield 'HTML named .jpg' => ['photo.jpg', $html, 'image/jpeg', null];
        yield 'HTML named .txt' => ['notes.txt', $html, 'text/plain', null];
        yield 'HTML named .csv' => ['points.csv', $html, 'text/csv', null];
        yield 'a program named .pdf' => ['report.pdf', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF" . str_repeat("\0", 200), 'application/pdf', null];
        yield 'a picture named .pdf' => ['report.pdf', $jpeg, 'application/pdf', 'jpg'];
        yield 'a picture announced as text' => ['photo.jpg', $jpeg, 'text/html', 'jpg'];
        yield 'a damaged picture' => ['photo.jpg', substr($jpeg, 0, 40), 'image/jpeg', null];
        yield 'captions with HTML' => ['talk.vtt', "WEBVTT\n\n00:00.000 --> 00:01.000\n<script>alert(1)</script><b onclick=x>hi</b>\n", 'text/vtt', 'vtt'];
        yield 'captions that are a page' => ['talk.vtt', $html, 'text/vtt', null];

        // Files that unpack to something huge: pictures are measured before they are drawn; archives are never unpacked.
        yield 'PNG that says it is 30000 × 30000' => ['huge.png', self::pngClaiming(30000, 30000), 'image/png', null];
        yield 'PNG that says it is 1 × 100000000' => ['huge.png', self::pngClaiming(1, 100_000_000), 'image/png', null];
        yield 'PNG that says it is 0 × 0' => ['empty.png', self::pngClaiming(0, 0), 'image/png', null];
        yield 'ZIP of 20 MB of zeros' => ['bomb.zip', self::zip(['zeros.bin' => str_repeat("\0", 20 * 1024 * 1024)]), 'application/zip', 'zip'];
        yield 'ZIP in a ZIP' => ['bomb.zip', self::zip(['inner.zip' => self::zip(['zeros.bin' => str_repeat("\0", 5 * 1024 * 1024)])]), 'application/zip', 'zip'];
        yield 'ZIP with a path out' => ['evil.zip', self::zip(['../../../public/evil.php' => '<?php echo 1;']), 'application/zip', 'zip'];
        yield 'Word file of 20 MB of zeros' => ['report.docx', self::docx(str_repeat("\0", 20 * 1024 * 1024)), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'];

        // File names.
        foreach ([
            'folders' => '../../../../public/evil.jpg',
            'Windows folders' => '..\\..\\..\\public\\evil.jpg',
            'NUL' => "photo.php\0.jpg",
            'right-to-left override' => "photo\u{202E}gpj.php",
            'right-to-left mark' => "\u{200F}photo.jpg",
            'byte order mark' => "\u{FEFF}photo.jpg",
            'line breaks' => "photo\r\nSet-Cookie: x=1.jpg",
            'not UTF-8' => "photo\xC3\x28\xFF.jpg",
            'a device name' => 'CON.jpg',
            'only dots' => '...',
            'empty' => '',
            'HTML' => '<img src=x onerror=alert(1)>.jpg',
            'very long' => str_repeat('a', 5000) . '.jpg',
            'very long, many bytes a character' => str_repeat('🙂', 2000) . '.jpg',
        ] as $what => $name) {
            yield 'file name: ' . $what => [$name, $jpeg, 'image/jpeg', 'jpg'];
        }
    }

    #[DataProvider('files')]
    public function testAHostileFileIsRefusedOrMadeHarmless(string $name, string $contents, string $type, ?string $extension): void
    {
        $case = json_encode(mb_substr($name, 0, 80), JSON_INVALID_UTF8_SUBSTITUTE) . ' ' . strlen($contents) . ' bytes';

        $response = $this->upload($name, $contents, $type);

        $this->fuzz->assertClassicAnswered($response, $this->fuzz->cleo, $case);
        $stored = $this->fuzz->connection()->fetchAllAssociative('SELECT storage_key, file_name, original_name, mime_type FROM media');
        if ($extension === null) {
            self::assertSame('/admin/media', $response->getHeaderLine('Location'), $case);
            self::assertSame([], $stored, $case);
        } else {
            self::assertCount(1, $stored, $case);
            $file = is_string($stored[0]['file_name']) ? $stored[0]['file_name'] : '';
            $original = is_string($stored[0]['original_name']) ? $stored[0]['original_name'] : '';
            self::assertStringEndsWith('.' . $extension, $file, $case);
            self::assertTrue(mb_check_encoding($original, 'UTF-8'), $case);
            self::assertDoesNotMatchRegularExpression('#[\x00-\x1F\x7F/\\\\]|\x{202E}|\x{200F}|\x{FEFF}#u', $original, $case);
            self::assertLessThanOrEqual(255, mb_strlen($original), $case);
            $this->assertNoScriptKept(is_string($stored[0]['storage_key']) ? $stored[0]['storage_key'] : '', $file, $case);
        }
        $this->fuzz->assertNothingWrittenOutside($case);
        $this->fuzz->assertNothingReachable($case);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function uploadErrors(): iterable
    {
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION] as $error) {
            yield 'PHP upload error ' . $error => [$error];
        }
    }

    /**
     * What PHP reports when a file didn't arrive whole: always a sentence, never a server error.
     */
    #[DataProvider('uploadErrors')]
    public function testAFileThatDidNotArriveIsExplained(int $error): void
    {
        $file = new UploadedFile(Stream::create('x'), 1, $error, 'photo.jpg', 'image/jpeg');

        $response = $this->fuzz->cleo->submit('/admin/media', [], self::PATH, ['file' => $file]);

        $this->fuzz->assertClassicAnswered($response, $this->fuzz->cleo, 'error ' . $error);
        self::assertSame('/admin/media', $response->getHeaderLine('Location'));
        self::assertSame(0, $this->fuzz->count('media'));
        $this->fuzz->assertNothingWrittenOutside('error ' . $error);
    }

    public function testNoFileAndAnEmptyFileAreExplained(): void
    {
        foreach (['no file' => [], 'empty file' => ['file' => new UploadedFile(Stream::create(''), 0, UPLOAD_ERR_OK, 'photo.jpg', 'image/jpeg')]] as $case => $files) {
            $response = $this->fuzz->cleo->submit('/admin/media', [], self::PATH, $files);
            $this->fuzz->assertClassicAnswered($response, $this->fuzz->cleo, $case);
            self::assertSame('/admin/media', $response->getHeaderLine('Location'), $case);
        }
        self::assertSame(0, $this->fuzz->count('media'));
    }

    /**
     * Someone without media rights, or not signed in, can't add a file at all.
     */
    public function testOnlyPeopleWhoUploadCanSendAFile(): void
    {
        $page = (string) $this->fuzz->cleo->request('GET', '/admin/media')->getBody();
        self::assertSame(1, preg_match('/name="csrf_name" value="([^"]+)".*?name="csrf_value" value="([^"]+)"/s', $page, $token));
        foreach (['member' => $this->fuzz->max, 'visitor' => $this->fuzz->guest] as $case => $who) {
            $file = new UploadedFile(Stream::create(MediaFixture::jpeg(40, 30)), 0, UPLOAD_ERR_OK, 'photo.jpg', 'image/jpeg');
            $response = $who->request('POST', self::PATH, ['csrf_name' => html_entity_decode($token[1]), 'csrf_value' => html_entity_decode($token[2])], [], ['file' => $file]);
            self::assertContains($response->getStatusCode(), [303, 400, 403, 404], $case);
            self::assertLessThan(500, $response->getStatusCode(), $case);
        }
        self::assertSame(0, $this->fuzz->count('media'));
        $this->fuzz->assertNothingWrittenOutside('without rights');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function randomCases(): iterable
    {
        return Fuzz::cases(12);
    }

    /**
     * Random bytes behind a random file signature, with a random name and announced type.
     */
    #[DataProvider('randomCases')]
    public function testRandomFilesKeepEveryRule(int $number): void
    {
        $random = Fuzz::random($number);
        $name = Fuzz::fileName($random);
        $contents = self::content($random);
        $type = ['image/jpeg', 'image/png', 'image/svg+xml', 'text/html', 'application/pdf', 'application/octet-stream', '', Fuzz::headerValue($random)][$random->getInt(0, 7)];

        $response = $this->upload($name, $contents, $type);

        $this->fuzz->assertClassicAnswered($response, $this->fuzz->cleo, 'random');
        foreach ($this->fuzz->connection()->fetchAllAssociative('SELECT storage_key, file_name, original_name FROM media') as $row) {
            $original = is_string($row['original_name']) ? $row['original_name'] : '';
            self::assertTrue(mb_check_encoding($original, 'UTF-8'));
            self::assertDoesNotMatchRegularExpression('#[\x00-\x1F\x7F/\\\\]|\x{202E}#u', $original);
            $this->assertNoScriptKept(is_string($row['storage_key']) ? $row['storage_key'] : '', is_string($row['file_name']) ? $row['file_name'] : '', 'random');
        }
        $this->fuzz->assertNothingWrittenOutside('random');
        $this->fuzz->assertNothingReachable('random');
    }

    private function upload(string $name, string $contents, string $type): ResponseInterface
    {
        $file = new UploadedFile(Stream::create($contents), strlen($contents), UPLOAD_ERR_OK, $name, $type);

        return $this->fuzz->cleo->submit('/admin/media', [], self::PATH, ['file' => $file]);
    }

    /**
     * A stored picture was drawn again, so no script or page survived in it. Any other file keeps its bytes, and is
     * only ever served as a download that can't run ({@see UploadFuzzSite::assertNothingReachable()}).
     */
    private function assertNoScriptKept(string $key, string $file, string $case): void
    {
        if (preg_match('/\.(jpg|png|gif|webp)$/', $file) !== 1) {
            return;
        }
        $served = (string) $this->fuzz->cleo->request('GET', '/media/' . $key . '/' . $file)->getBody();
        self::assertNotSame('', $served, $case);
        self::assertDoesNotMatchRegularExpression('#<script|<\?php|<html|PK\x03\x04#i', $served, $case);
    }

    private static function content(Randomizer $random): string
    {
        $signatures = ["\xFF\xD8\xFF\xE0", "\x89PNG\r\n\x1A\n", 'GIF89a', '%PDF-1.4', "PK\x03\x04", '<svg ', '<!doctype html>', '<?php ', 'WEBVTT', "RIFF\0\0\0\0WEBP", "\0\0\0\x20ftypisom", '', 'MZ'];
        $start = $signatures[$random->getInt(0, count($signatures) - 1)];

        return match ($random->getInt(0, 4)) {
            0 => MediaFixture::jpeg($random->getInt(1, 60), $random->getInt(1, 60)) . Fuzz::bytes($random),
            1 => MediaFixture::png($random->getInt(1, 60), $random->getInt(1, 60)) . ($random->getInt(0, 1) === 0 ? '' : '<script>alert(1)</script>'),
            2 => $start . Fuzz::bytes($random, 4000),
            3 => $start . str_repeat('<script>alert(1)</script>', $random->getInt(1, 50)),
            default => self::pngClaiming($random->getInt(0, 200_000), $random->getInt(0, 200_000)),
        };
    }

    /**
     * A PNG whose header claims any size, followed by a few bytes of image data that don't match it.
     */
    private static function pngClaiming(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1A\n"
            . $chunk('IHDR', pack('NN', $width, $height) . "\x08\x02\x00\x00\x00")
            . $chunk('IDAT', (string) gzcompress(str_repeat("\0", 1000)))
            . $chunk('IEND', '');
    }

    /**
     * @param array<string, string> $entries
     */
    private static function zip(array $entries): string
    {
        $zip = new ZipWriter();
        foreach ($entries as $name => $contents) {
            $zip->add($name, $contents, new DateTimeImmutable('2026-01-01'));
        }

        return $zip->bytes();
    }

    private static function docx(string $body): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>',
        ]);
    }
}
