<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Media\Admin;

use SightPress\Core\Tests\Support\Assistant\NoAssistant;
use SightPress\Core\Tests\Support\Text;
use DateTimeImmutable;
use Monolog\Level;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Assistant\Contract\AssistantInsert;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Http\Upload\ServerLimits;
use SightPress\Core\Http\Upload\ServerLimitsCheck;
use SightPress\Core\Media\Admin\Http\MediaCaptionsHandler;
use SightPress\Core\Media\Admin\Http\MediaDeleteHandler;
use SightPress\Core\Media\Admin\Http\MediaItemHandler;
use SightPress\Core\Media\Admin\Http\MediaLibraryHandler;
use SightPress\Core\Media\Admin\Http\MediaUploadHandler;
use SightPress\Core\Media\Admin\MediaAdmin;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Entity\Media;
use SightPress\Core\Media\MediaEditor;
use SightPress\Core\Media\MediaFormat;
use SightPress\Core\Media\MediaLimits;
use SightPress\Core\Media\Upload\ChunkedUploads;
use SightPress\Core\Media\Upload\UploadFolder;
use SightPress\Core\Media\Upload\UploadSessions;
use SightPress\Core\Media\UploadAllowance;
use SightPress\Core\Media\MediaTypes;
use SightPress\Core\Media\OriginMediaUrlGenerator;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Tenant\Environment;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Core\Tests\Support\AdminFixture;
use SightPress\Core\Tests\Support\MediaFixture;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Core\Tests\Support\ServerLimitsFixture;
use SightPress\Core\User\Entity\User;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

#[CoversClass(MediaAdmin::class)]
#[CoversClass(MediaLibraryHandler::class)]
#[CoversClass(MediaUploadHandler::class)]
#[CoversClass(MediaItemHandler::class)]
#[CoversClass(MediaDeleteHandler::class)]
#[CoversClass(MediaCaptionsHandler::class)]
#[UsesNamespace('SightPress\Core')]
final class MediaAdminHandlersTest extends TestCase
{
    private AdminFixture $admin;

    private MediaFixture $media;

    private Session $session;

    private User $ada;

    private User $cleo;

    private int $stored = 0;

    protected function setUp(): void
    {
        $this->admin = new AdminFixture();
        $this->media = new MediaFixture();
        $this->session = new Session();
        $this->ada = $this->admin->auth->user('ada@example.org', 'admin');
        $this->cleo = $this->admin->auth->user('cleo@example.org', 'contributor');
    }

    protected function tearDown(): void
    {
        $this->media->remove();
    }

    public function testOnlyPeopleWhoUploadMediaUseTheLibrary(): void
    {
        $max = $this->admin->auth->user('max@example.org', 'member');

        $this->expectException(HttpForbiddenException::class);
        $this->library($max);
    }

    public function testAnEmptyLibraryOffersTheUploadForm(): void
    {
        $html = (string) $this->library($this->cleo)->getBody();

        self::assertStringContainsString('<title>Media - Admin - Demo</title>', $html);
        self::assertStringContainsString('<a href="/admin/media" aria-current="page">Media</a>', $html);
        self::assertStringContainsString('action="/admin/media/upload" method="post" enctype="multipart/form-data"', $html);
        self::assertMatchesRegularExpression('#<input type="file"[^>]+accept="\.jpg,\.png,#', $html);
        self::assertStringContainsString('<p id="media-upload-status" class="media-upload__status" aria-live="polite"></p>', $html);
        self::assertStringContainsString('There are no files yet. Upload one above.', $html);
        self::assertMatchesRegularExpression('#<script src="/assets/[^"]*js/media-upload\.js[^"]*" defer data-form="upload" data-chunk-bytes="\d+"#', $html);
    }

    public function testFilesAreAGridOfCardsOrADataTableAndTheChoiceIsKept(): void
    {
        $picture = $this->upload('lighthouse.jpg', MediaFixture::jpeg(800, 600));
        $this->upload('report.pdf', "%PDF-1.4\n%%EOF\n");
        $picture->describe('en-GB', 'A lighthouse at dusk', null, new DateTimeImmutable());
        $this->media->repository()->save($picture);

        $grid = (string) $this->library($this->cleo)->getBody();
        self::assertStringContainsString('<a href="?view=grid" aria-current="true">Grid</a>', $grid);
        self::assertMatchesRegularExpression('#<img class="media-card__thumb" src="/media/[0-9a-f]{32}/320w/lighthouse\.jpg" width="800" height="600" alt="" loading="lazy" decoding="async">#', $grid);
        self::assertStringContainsString('<a class="media-card__name" href="/admin/media/' . $picture->id() . '">lighthouse.jpg</a>', $grid);
        self::assertStringContainsString('<span class="media-card__thumb media-card__thumb--file" aria-hidden="true">PDF</span>', $grid);
        self::assertStringContainsString('JPEG, ', $grid);

        $list = (string) $this->library($this->cleo, '?view=list')->getBody();
        self::assertStringContainsString('<a href="?view=list" aria-current="true">List</a>', $list);
        self::assertStringContainsString('<caption id="media-caption">Files, newest first (2 in all)</caption>', $list);
        self::assertStringContainsString('<td>A lighthouse at dusk</td>', $list);
        self::assertStringContainsString('<td>Not needed</td>', $list);
        self::assertStringContainsString('<td>Not published</td>', $list);

        self::assertStringContainsString('<caption id="media-caption">', (string) $this->library($this->cleo)->getBody(), 'the view is remembered');
    }

    public function testMissingAltTextIsPointedOutInBothViews(): void
    {
        $this->upload('dusk.png', MediaFixture::png());

        self::assertStringContainsString('<strong>alt text missing</strong>', (string) $this->library($this->cleo, '?view=grid')->getBody());
        self::assertStringContainsString('<td><strong>Missing</strong></td>', (string) $this->library($this->cleo, '?view=list')->getBody());
    }

    public function testLongLibrariesArePaged(): void
    {
        $format = new MediaFormat('application/pdf', MediaKind::Document, 'pdf', 'PDF');
        for ($i = 1; $i <= MediaLibraryHandler::PER_PAGE + 1; $i++) {
            $this->media->repository()->save(new Media(sprintf('%032x', $i), sprintf('%064x', $i), $format, 'f.pdf', "File {$i}.pdf", 1, null, null, [], null, new DateTimeImmutable(sprintf('2026-11-16 00:00:%02d UTC', $i % 60))->modify("+{$i} minutes")));
        }

        $first = (string) $this->library($this->cleo)->getBody();
        self::assertStringContainsString('<nav class="pagination" aria-label="Pages of files">', $first);
        self::assertStringContainsString('File 49.pdf', $first);
        self::assertStringNotContainsString('>File 1.pdf<', $first);

        self::assertStringContainsString('>File 1.pdf<', (string) $this->library($this->cleo, '?page=9')->getBody(), 'past the end shows the last page');
    }

    public function testUploadingGoesToTheNewFileAndSaysWhatToDoNext(): void
    {
        $response = $this->send($this->cleo, new UploadedFile(Stream::create(MediaFixture::png()), 100, UPLOAD_ERR_OK, 'Dusk.png'));

        $media = $this->media->repository()->newest(1)[0];
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/media/' . $media->id(), Text::of($response->getHeaderLine('Location')));
        self::assertSame(['Dusk.png has been uploaded. Describe it below, so everyone can understand it.'], Text::of(array_map(strval(...), Flash::take($this->session))));
        self::assertSame($this->cleo->id(), $media->uploadedBy());

        $this->send($this->cleo, new UploadedFile(Stream::create(MediaFixture::png()), 100, UPLOAD_ERR_OK, 'Again.png'));
        self::assertSame(['Dusk.png is already in the library, so it wasn’t added again. Here it is.'], Text::of(array_map(strval(...), Flash::take($this->session))));
    }

    public function testTheProgressScriptGetsTheAddressAsJson(): void
    {
        $response = $this->send($this->cleo, new UploadedFile(Stream::create(MediaFixture::png()), 100, UPLOAD_ERR_OK, 'Dusk.png'), xhr: true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', Text::of($response->getHeaderLine('Content-Type')));
        self::assertSame(json_encode(['location' => '/admin/media/' . $this->media->repository()->newest(1)[0]->id()], JSON_UNESCAPED_SLASHES), (string) $response->getBody());

        $refused = $this->send($this->cleo, null, xhr: true);
        self::assertSame('{"location":"/admin/media"}', Text::of((string) $refused->getBody()));
    }

    public function testARefusedFileIsExplainedInTheLibrarysErrorSummary(): void
    {
        $response = $this->send($this->cleo, new UploadedFile(Stream::create('<svg xmlns="http://www.w3.org/2000/svg"/>'), 40, UPLOAD_ERR_OK, 'logo.svg'));
        self::assertSame('/admin/media', Text::of($response->getHeaderLine('Location')));

        $library = $this->library($this->cleo);
        self::assertSame(422, $library->getStatusCode());
        $html = (string) $library->getBody();
        self::assertStringContainsString('<title>1 error: Media - Admin - Demo</title>', $html);
        self::assertStringContainsString('This type of file can&#039;t be uploaded.', $html);
        self::assertSame(200, $this->library($this->cleo)->getStatusCode(), 'the error is shown once');

        $this->send($this->cleo, null);
        self::assertStringContainsString('Choose a file to upload.', (string) $this->library($this->cleo)->getBody());
    }

    public function testAPicturesPageHasAPreviewItsFactsAndADetailsForm(): void
    {
        $picture = $this->upload('lighthouse.jpg', MediaFixture::jpeg(800, 600));

        $html = (string) $this->item($this->cleo, $picture)->getBody();

        self::assertStringContainsString('<title>lighthouse.jpg - Admin - Demo</title>', $html);
        self::assertMatchesRegularExpression('#<img src="/media/[0-9a-f]{32}/640w/lighthouse\.jpg" width="800" height="600" alt="" loading="eager" decoding="async">#', $html);
        self::assertStringContainsString('This picture has no alt text yet.', $html);
        self::assertStringContainsString('<dt>Dimensions</dt><dd>800 × 600 pixels</dd>', $html);
        self::assertStringContainsString('<dt>Status</dt><dd>Not published</dd>', $html);
        self::assertMatchesRegularExpression('#<label for="details-alt-0">\s*Alt text \(optional\)#', $html);
        self::assertStringNotContainsString('name="transcript"', $html);
        self::assertStringNotContainsString('name="published"', $html, 'contributors may not publish');
        self::assertStringContainsString('Only editors and admins can publish or unpublish files.', $html);
        self::assertStringContainsString('<a href="/admin/media/' . $picture->id() . '/delete">Delete this file</a>', $html, 'their own unpublished file');
    }

    public function testDescribingAFileSavesItAndSaysSo(): void
    {
        $picture = $this->upload('lighthouse.jpg', MediaFixture::jpeg(800, 600));

        $response = $this->item($this->ada, $picture, ['alt_0' => 'A lighthouse at dusk', 'caption_0' => 'Our lighthouse', 'published' => '1']);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(['The details of lighthouse.jpg have been saved.'], Text::of(array_map(strval(...), Flash::take($this->session))));
        self::assertSame(['A lighthouse at dusk', 'Our lighthouse', true], Text::of([$picture->altText('en-GB'), $picture->caption('en-GB'), $picture->isPublished()]));
        $html = (string) $this->item($this->ada, $picture)->getBody();
        self::assertMatchesRegularExpression('#<img src="[^"]+" width="800" height="600" alt="A lighthouse at dusk"#', $html);
        self::assertMatchesRegularExpression('#value="1" checked name="published"#', $html);

        $this->item($this->ada, $picture, ['alt_0' => 'A lighthouse at dusk', 'caption_0' => 'Our lighthouse', 'published' => '1']);
        self::assertSame(['Nothing was changed.'], Text::of(array_map(strval(...), Flash::take($this->session))));
    }

    public function testContributorsCantPublishWhateverTheySend(): void
    {
        $picture = $this->upload('lighthouse.jpg', MediaFixture::jpeg(800, 600));

        $this->item($this->cleo, $picture, ['alt_0' => 'A lighthouse', 'caption_0' => '', 'published' => '1']);

        self::assertFalse($picture->isPublished());
        self::assertSame('A lighthouse', Text::of($picture->altText('en-GB')));
    }

    public function testTooLongTextIsExplained(): void
    {
        $picture = $this->upload('lighthouse.jpg', MediaFixture::jpeg(800, 600));

        $response = $this->item($this->cleo, $picture, ['alt_0' => str_repeat('a', Media::ALT_MAX_LENGTH + 1), 'caption_0' => '']);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Alt text must be 1000 characters or fewer', (string) $response->getBody());
        self::assertNull($picture->altText('en-GB'));
    }

    public function testVideoAndAudioHaveATranscriptAndPlayersAndEachLanguageItsFields(): void
    {
        $video = $this->stored(new MediaFormat('video/mp4', MediaKind::Video, 'mp4', 'MP4'), 'Tour.mp4');
        $audio = $this->stored(new MediaFormat('audio/mpeg', MediaKind::Audio, 'mp3', 'MP3'), 'Talk.mp3');
        $site = PageFixture::site(['en-GB', 'pt-BR']);

        $html = (string) $this->item($this->ada, $video, site: $site)->getBody();
        self::assertMatchesRegularExpression('#<video src="/media/[0-9a-f]{32}/tour\.mp4" controls preload="metadata"></video>#', $html);
        self::assertMatchesRegularExpression('#Caption in British English \(optional\)#', $html);
        self::assertMatchesRegularExpression('#Caption in Brazilian Portuguese \(optional\)#', $html);
        self::assertStringNotContainsString('Alt text', $html);
        self::assertStringContainsString('name="transcript_0"', $html);
        self::assertStringContainsString('name="transcript_1"', $html);
        self::assertStringContainsString('Leave it empty to use the transcript in the main language.', $html);

        self::assertMatchesRegularExpression('#<audio src="[^"]+" controls preload="metadata"></audio>#', (string) $this->item($this->ada, $audio, site: $site)->getBody());
        $this->item($this->ada, $audio, ['caption_0' => '', 'caption_1' => 'Palestra', 'transcript_0' => 'Hello.', 'transcript_1' => 'Olá.', 'published' => ''], site: $site);
        self::assertSame(['Palestra', 'Hello.', 'Olá.'], Text::of([$audio->caption('pt-BR'), $audio->transcript('en-GB'), $audio->transcript('pt-BR')]));
    }

    public function testDocumentsHaveNoPreview(): void
    {
        $pdf = $this->stored(new MediaFormat('application/pdf', MediaKind::Document, 'pdf', 'PDF'), 'Report.pdf');

        $html = (string) $this->item($this->cleo, $pdf)->getBody();

        self::assertStringNotContainsString('<img src', $html);
        self::assertStringNotContainsString('<video', $html);
        self::assertStringNotContainsString('<dt>Dimensions</dt>', $html);
        self::assertStringNotContainsString('Delete this file', $html, 'someone else’s file');
    }

    public function testUnknownFilesAreNotFound(): void
    {
        foreach (['999', 'x', null] as $id) {
            try {
                $this->itemHandler()->handle($this->request($this->cleo, 'GET', '/admin/media/x', [], $id));
                self::fail('Found ' . var_export($id, true));
            } catch (HttpNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDeletingAsksFirstThenDeletes(): void
    {
        $picture = $this->upload('lighthouse.jpg', MediaFixture::jpeg(800, 600));
        $id = (int) $picture->id();

        $html = (string) $this->delete($this->ada, $picture, 'GET')->getBody();
        self::assertStringContainsString('<title>Delete lighthouse.jpg? - Admin - Demo</title>', $html);
        self::assertStringContainsString('<form action="/admin/media/' . $id . '/delete" method="post">', $html);
        self::assertStringContainsString('Delete lighthouse.jpg</button>', $html);
        self::assertStringContainsString('<a href="/admin/media/' . $id . '">Keep the file and go back</a>', $html);
        self::assertNotNull($this->media->repository()->find($id));

        $response = $this->delete($this->ada, $picture, 'POST');
        self::assertSame('/admin/media', Text::of($response->getHeaderLine('Location')));
        self::assertSame(['lighthouse.jpg has been deleted.'], Text::of(array_map(strval(...), Flash::take($this->session))));
        self::assertNull($this->media->repository()->find($id));
        self::assertSame([], Text::of($this->media->stored()));
    }

    public function testWhoMayDelete(): void
    {
        $own = $this->upload('mine.png', MediaFixture::png());
        $theirs = $this->stored(new MediaFormat('application/pdf', MediaKind::Document, 'pdf', 'PDF'), 'Theirs.pdf');
        $contributor = new Actor((int) $this->cleo->id(), ['media.upload']);

        self::assertTrue(MediaAdmin::canDelete($contributor, $own));
        self::assertFalse(MediaAdmin::canDelete($contributor, $theirs));
        self::assertFalse(MediaAdmin::canDelete(new Actor(null, ['media.upload']), $theirs));
        self::assertTrue(MediaAdmin::canDelete(new Actor(1, ['media.upload', 'media.publish']), $theirs));
        $own->publish(new DateTimeImmutable());
        self::assertFalse(MediaAdmin::canDelete($contributor, $own), 'not once it is published');

        $this->expectException(HttpForbiddenException::class);
        $this->delete($this->cleo, $own, 'GET');
    }

    public function testTheFieldSaysHowLargeAFileCanBeAndTheBrowserChecksIt(): void
    {
        $html = (string) $this->library($this->cleo)->getBody();

        self::assertStringContainsString('Largest file you can upload: pictures 20 MB, documents 50 MB, audio files 200 MB and videos 1 GB. Without JavaScript, the limit is lower: Largest file you can upload: pictures 20 MB, documents 50 MB, audio files 64 MB and videos 64 MB.', $html);
        self::assertStringContainsString('data-max-bytes="{&quot;image&quot;:20971520,&quot;video&quot;:1073741824,&quot;audio&quot;:209715200,&quot;*&quot;:52428800}"', $html);
        self::assertStringContainsString('data-chunk-bytes="8388608"', $html);
        self::assertStringContainsString('data-size-error="{name} is too large ({size}). Files of this type can be at most {max}." data-error-prefix="Error:"', $html);
        self::assertStringNotContainsString('server-problems', $html);
    }

    public function testTheFieldNamesNoLowerLimitWhenThereIsNone(): void
    {
        $html = (string) $this->library($this->cleo, '', ServerLimitsFixture::standard(upload: null, post: null, proxy: null))->getBody();

        self::assertStringContainsString('audio files 200 MB and videos 1 GB. New files stay unpublished', $html);
        self::assertStringNotContainsString('Without JavaScript', $html);
    }

    public function testPeopleWhoManageTheSettingsSeeServerSettingsThatStopUploads(): void
    {
        $html = (string) $this->library($this->ada, '', ServerLimitsFixture::phpDefaults())->getBody();
        self::assertStringContainsString('<h2 id="server-problems-title">Your server’s settings stop some uploads</h2>', $html);
        self::assertStringContainsString('Largest file you can upload: pictures 2 MB, documents 2 MB, audio files 2 MB and videos 2 MB.', $html);

        self::assertStringNotContainsString('server-problems', (string) $this->library($this->cleo, '', ServerLimitsFixture::phpDefaults())->getBody());
    }

    private function library(User $actor, string $query = '', ?ServerLimits $server = null): ResponseInterface
    {
        $server ??= ServerLimitsFixture::standard();

        return new MediaLibraryHandler(
            $this->admin->shell(),
            $this->media->repository(),
            new MediaTypes(),
            new OriginMediaUrlGenerator(),
            $this->admin->auth->site,
            new UploadAllowance(new MediaLimits(), $server),
            ServerLimitsFixture::notice($server, $this->admin->auth->database->connection, $this->admin->auth->database->settings(), $this->admin->auth->clock),
            new ChunkedUploads(
                new UploadSessions($this->media->database->connection),
                new UploadFolder(new TenantConfig('/srv', Environment::Test, false, '/srv/r', '/srv/s', '/srv/c', '/srv/l', Level::Error, uploadTempPath: $this->media->directory->path . '/parts'), $this->admin->auth->site),
                new MediaTypes(),
                new MediaLimits(),
                $this->media->uploader(),
                $server,
                new TenantConfig('/srv', Environment::Test, false, '/srv/r', '/srv/s', '/srv/c', '/srv/l', Level::Error),
                $this->media->clock,
            ),
        )
            ->handle($this->request($actor, 'GET', MediaAdmin::PATH . $query));
    }

    private function send(User $actor, ?UploadedFile $file, bool $xhr = false): ResponseInterface
    {
        $request = $this->request($actor, 'POST', MediaUploadHandler::PATH)->withUploadedFiles($file === null ? [] : ['file' => $file]);

        return new MediaUploadHandler($this->admin->shell(), $this->media->uploader(), $this->admin->auth->http)
            ->handle($xhr ? $request->withHeader('X-Requested-With', 'XMLHttpRequest') : $request);
    }

    public function testAVideoGetsCaptionsPerLanguageAndABadFileIsExplained(): void
    {
        $video = $this->stored(new MediaFormat('video/mp4', MediaKind::Video, 'mp4', 'MP4'), 'tour.mp4');
        $screen = (string) $this->item($this->ada, $video)->getBody();
        self::assertStringContainsString('<h2 id="media-captions-title" tabindex="-1">Captions</h2>', $screen);
        self::assertStringContainsString('No captions yet.', $screen, 'one language: nothing about languages');

        $refused = $this->captions($this->ada, $video, ['language' => '0'], "WEBVTT\n\n00:05.000 --> 00:01.000\nHello\n");
        self::assertSame(MediaAdmin::path($video), $refused->getHeaderLine('Location'), 'no fragment: it would take focus from the error summary');
        self::assertSame([], $video->captionFiles());
        $explained = (string) $this->item($this->ada, $video)->getBody();
        self::assertStringContainsString('mistake on line 3', $explained);
        self::assertStringNotContainsString('mistake on line 3', (string) $this->item($this->ada, $video)->getBody(), 'said once');

        self::assertSame(303, $this->captions($this->ada, $video, ['language' => '0'], "WEBVTT\n\n00:01.000 --> 00:02.000\nHello\n", 'tour.en.vtt')->getStatusCode());
        /** @var array<string, int> $tracks */
        $tracks = $video->captionFiles();
        $id = $tracks['en-GB'] ?? self::fail('No captions.');
        self::assertStringContainsString('tour.en.vtt</a> (Not published)', (string) $this->item($this->ada, $video)->getBody());

        $this->captions($this->ada, $video, ['language' => '0', 'remove' => '1']);
        self::assertSame([], $video->captionFiles());
        self::assertNotNull($this->media->repository()->find($id), 'the file stays in the library');
    }

    public function testCaptionsMustBeWebVttAndForAVideoInALanguageOfTheSite(): void
    {
        $video = $this->stored(new MediaFormat('video/mp4', MediaKind::Video, 'mp4', 'MP4'), 'tour.mp4');
        $count = $this->media->repository()->count();

        $this->captions($this->ada, $video, ['language' => '0']);
        self::assertStringContainsString('Choose a file to upload.', (string) $this->item($this->ada, $video)->getBody());

        $this->captions($this->ada, $video, ['language' => '0'], MediaFixture::png(), 'picture.png');
        self::assertStringContainsString('Choose a captions file in WebVTT format', (string) $this->item($this->ada, $video)->getBody());
        self::assertSame($count, $this->media->repository()->count(), 'the wrong file isn\'t kept');

        $existing = $this->upload('kept.png', MediaFixture::png(20, 20));
        $this->captions($this->ada, $video, ['language' => '0'], MediaFixture::png(20, 20), 'again.png');
        self::assertNotNull($this->media->repository()->find((int) $existing->id()), 'a file already in the library stays');

        foreach ([['language' => '9'], ['language' => 'x'], []] as $body) {
            try {
                $this->captions($this->ada, $video, $body);
                self::fail('Accepted.');
            } catch (HttpNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(HttpNotFoundException::class);
        $this->captions($this->ada, $existing, ['language' => '0']);
    }

    public function testATranscriptFromTheAssistantStaysMarkedUntilAPersonChecksIt(): void
    {
        $audio = $this->stored(new MediaFormat('audio/mpeg', MediaKind::Audio, 'mp3', 'MP3'), 'talk.mp3');
        AssistantInsert::keep($this->session, MediaAdmin::path($audio), 'transcript_0', 'Tidied, by the assistant.');
        $filled = (string) $this->item($this->ada, $audio)->getBody();
        self::assertStringContainsString('name="transcript_suggestion_0" id="transcript-suggestion-0" value="Tidied, by the assistant."', $filled);
        self::assertStringContainsString('I checked the transcript against the recording', $filled);

        $fields = ['caption_0' => '', 'transcript_0' => "Tidied,\r\nby hand.", 'transcript_suggestion_0' => "Tidied,\nby hand.", 'published' => ''];
        $this->item($this->ada, $audio, $fields);
        self::assertTrue($audio->isTranscriptSuggested('en-GB'), 'line endings from the browser don\'t count as a change');
        self::assertStringContainsString('id="details-transcript-checked-0"', (string) $this->item($this->ada, $audio)->getBody(), 'still asks after a reload');

        self::assertSame(422, $this->item($this->ada, $audio, ['transcript_0' => str_repeat('x', Media::TRANSCRIPT_MAX_LENGTH + 1), 'transcript_suggestion_0' => 'Kept.'])->getStatusCode());

        $this->item($this->ada, $audio, ['transcript_checked_0' => '1'] + $fields);
        self::assertFalse($audio->isTranscriptSuggested('en-GB'));
    }

    public function testAnInsertedAltTextOrUnknownFieldIsHandledOnTheFilesPage(): void
    {
        $picture = $this->upload('room.png', MediaFixture::png(30, 30));
        AssistantInsert::keep($this->session, MediaAdmin::path($picture), 'caption_0', 'Not for this field.');
        self::assertStringNotContainsString('Not for this field.', (string) $this->item($this->ada, $picture)->getBody());
    }

    /**
     * @param array<string, string> $body
     */
    private function captions(User $actor, Media $media, array $body, ?string $contents = null, string $name = 'captions.vtt'): ResponseInterface
    {
        $request = $this->request($actor, 'POST', MediaAdmin::path($media, '/captions'), $body, (string) $media->id());
        if ($contents !== null) {
            $request = $request->withUploadedFiles(['captions' => new UploadedFile(Stream::create($contents), strlen($contents), UPLOAD_ERR_OK, $name, 'text/vtt')]);
        }

        return new MediaCaptionsHandler($this->admin->shell(), new MediaAdmin($this->media->repository()), $this->editor(), $this->media->uploader(), $this->admin->auth->site)->handle($request);
    }

    /**
     * @param array<string, string> $body
     */
    private function item(User $actor, Media $media, array $body = [], ?Site $site = null): ResponseInterface
    {
        return $this->itemHandler($site)
            ->handle($this->request($actor, $body === [] ? 'GET' : 'POST', MediaAdmin::path($media), $body, (string) $media->id()));
    }

    private function itemHandler(?Site $site = null): MediaItemHandler
    {
        return new MediaItemHandler(
            $this->admin->shell(),
            $this->admin->auth->validator(),
            new MediaAdmin($this->media->repository()),
            $this->editor(),
            new MediaTypes(),
            new OriginMediaUrlGenerator(),
            $site ?? $this->admin->auth->site,
            NoAssistant::access(),
            $this->media->repository(),
        );
    }

    private function delete(User $actor, Media $media, string $method): ResponseInterface
    {
        return new MediaDeleteHandler($this->admin->shell(), new MediaAdmin($this->media->repository()), $this->editor())
            ->handle($this->request($actor, $method, MediaAdmin::path($media, '/delete'), $method === 'POST' ? ['confirm' => '1'] : [], (string) $media->id()));
    }

    private function editor(): MediaEditor
    {
        return new MediaEditor($this->media->repository(), $this->media->files(), $this->media->clock, $this->media);
    }

    /**
     * @param array<string, string> $body
     */
    private function request(User $actor, string $method, string $path, array $body = [], ?string $id = null): ServerRequestInterface
    {
        $request = $this->admin->request($actor, $method, $path, $body, $this->session);

        return $id === null ? $request : $request->withAttribute(MediaAdmin::ID_ATTRIBUTE, $id);
    }

    private function upload(string $name, string $contents): Media
    {
        return $this->media->uploader()->upload($this->media->file($name, $contents), $name, $this->cleo->id())->media;
    }

    private function stored(MediaFormat $format, string $name): Media
    {
        $this->stored++;
        $media = new Media(sprintf('%032x', 1000 + $this->stored), sprintf('%064x', 1000 + $this->stored), $format, strtolower($name), $name, 10, null, null, [], 999, new DateTimeImmutable());
        $this->media->repository()->save($media);

        return $media;
    }
}
