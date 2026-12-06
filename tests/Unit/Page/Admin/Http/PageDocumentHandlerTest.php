<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentConfirmation;
use SightPress\Core\Page\Admin\Document\DocumentEditor;
use SightPress\Core\Page\Admin\Document\DocumentView;
use SightPress\Core\Page\Admin\Document\EditorSwitch;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Page\Admin\Document\Text\TextCodec;
use SightPress\Core\Page\Admin\Editor\PageEditorScreen;
use SightPress\Core\Page\Admin\Editor\PageSaving;
use SightPress\Core\Page\Admin\Editor\SaveOutcome;
use SightPress\Core\Page\Admin\Http\PageDocumentHandler;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tests\Support\Document\JsonDocumentCodec;
use SightPress\Core\Tests\Support\PageAdminFixture;
use SightPress\Core\Tests\Support\Text;
use SightPress\Core\User\Entity\User;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

#[CoversClass(PageDocumentHandler::class)]
#[CoversClass(PageEditorScreen::class)]
#[CoversClass(PageSaving::class)]
#[CoversClass(SaveOutcome::class)]
#[CoversClass(DocumentView::class)]
#[CoversClass(DocumentEditor::class)]
#[CoversClass(DocumentConfirmation::class)]
#[CoversClass(EditorSwitch::class)]
#[CoversClass(PageEditors::class)]
#[UsesNamespace('SightPress\Core')]
final class PageDocumentHandlerTest extends TestCase
{
    private const string SETTING = 'page.editor_test';

    private PageAdminFixture $fixture;

    private User $editor;

    private User $contributor;

    private Page $page;

    /** @var list<array{type: string, version: int, data: array<string, mixed>}> */
    private array $blocks;

    protected function setUp(): void
    {
        $this->fixture = new PageAdminFixture();
        $this->fixture->documentEditors = [new DocumentEditor('test', 'Test notation', self::SETTING, new JsonDocumentCodec($this->fixture->blocks->types), 'Each block is written as JSON.', 'Test notation keeps everything.')];
        $this->editor = $this->fixture->admin->auth->user('bea@example.org', 'editor');
        $this->contributor = $this->fixture->admin->auth->user('cleo@example.org', 'contributor');
        $this->blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Every day', 'level' => 2]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>From <strong>9</strong>.</p>']],
        ];
        $this->page = $this->fixture->pages->editor()->create('en-GB', new PageContent('Opening hours', summary: 'When we are open.', blocks: $this->blocks), null, (int) $this->contributor->id());
    }

    public function testShowsThePageAsADocumentAndRemembersTheEditor(): void
    {
        $html = $this->get($this->editor);

        self::assertStringContainsString('<title>Edit “Opening hours” - Admin - Demo</title>', $html);
        self::assertStringContainsString('<form id="en-gb" action="/admin/pages/' . $this->page->id() . '/as/test" method="post" novalidate>', $html);
        self::assertStringContainsString('<label for="page-document">The page as Test notation</label>', $html);
        self::assertStringContainsString('<p class="document-editor__notice" id="page-document-notice"><strong>Test notation keeps everything.</strong></p>', $html);
        self::assertStringContainsString('aria-describedby="page-document-notice page-document-hint"', $html);
        self::assertStringContainsString(htmlspecialchars($this->written(), ENT_QUOTES | ENT_HTML5, 'UTF-8', false), $html);
        self::assertStringContainsString('<input type="hidden" name="basis" value="' . BlockDocument::basis($this->blocks) . '">', $html);
        self::assertStringContainsString('<li><button type="submit" name="op" value="switch:blocks" class="button button--secondary">Blocks</button></li>', $html);
        self::assertStringContainsString('<li><strong aria-current="true">Test notation</strong></li>', $html);
        self::assertStringContainsString('<div class="block-editor__preview-content"><h2', $html);
        self::assertStringNotContainsString('Block 1 of 2', $html, 'no block fields');
        self::assertSame('test', $this->fixture->session->get(PageEditors::SESSION));
    }

    public function testOnlyEditorsThatExistAndPeopleWhoMayEditUseIt(): void
    {
        foreach ([['/x?locale=fr-FR', 'test'], ['/x', 'nothing'], ['/x', null]] as [$path, $name]) {
            try {
                $this->handle($this->editor, 'GET', $path, [], $name);
                self::fail('Expected a 404.');
            } catch (HttpNotFoundException $exception) {
                self::assertStringContainsString('no such editor', $exception->getMessage());
            }
        }
        try {
            $this->handle($this->fixture->admin->auth->user('max@example.org', 'member'), 'GET');
            self::fail('Expected a 403.');
        } catch (HttpForbiddenException) {
        }
        $other = $this->fixture->pages->editor()->create('en-GB', new PageContent('Not yours'), null, (int) $this->editor->id());
        try {
            $this->fixture->handle($this->fixture->documentHandler(), $this->contributor, 'GET', '/x', id: (int) $other->id());
            self::fail('Expected a 404.');
        } catch (HttpNotFoundException) {
        }

        $this->page->changeState(PageState::InReview, new \DateTimeImmutable());
        $response = $this->handle($this->contributor, 'GET');
        self::assertSame([303, '/admin/pages/' . $this->page->id()], [$response->getStatusCode(), $response->getHeaderLine('Location')], 'people who can’t change the page now see the block view');
        $this->expectException(HttpForbiddenException::class);
        $this->handle($this->contributor, 'POST', '/x', $this->body());
    }

    public function testATurnedOffEditorGoesToTheBlockViewAndRefusesSavesWithTheTextShown(): void
    {
        $this->fixture->pages->database->settings()->set(self::SETTING, '0');

        $response = $this->handle($this->editor, 'GET', '/x?locale=pt-PT');
        self::assertSame('/admin/pages/' . $this->page->id() . '?locale=pt-PT', $response->getHeaderLine('Location'));
        self::assertSame(['That editor is turned off on this site, so the page is shown as blocks.'], $this->flash());

        $response = $this->handle($this->editor, 'POST', '/x', $this->body(['document' => 'My words']));
        $html = (string) $response->getBody();
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('Nothing was saved: this editor was turned off while you were writing.', $html);
        self::assertStringContainsString(' readonly>My words</textarea>', $html);
        self::assertStringNotContainsString('id="document-preview"', $html);
        self::assertStringNotContainsString('class="edit-as"', $html, 'no other editor is on');
    }

    public function testSavingAnUnchangedDocumentKeepsTheBlocksExactly(): void
    {
        $response = $this->post($this->body());

        self::assertSame([303, '/admin/pages/' . $this->page->id() . '/as/test'], [$response->getStatusCode(), $response->getHeaderLine('Location')]);
        self::assertSame(['Saved “Opening hours”.'], $this->flash());
        self::assertSame($this->blocks, $this->page->translation('en-GB')?->blocks());
    }

    public function testSavingMovedBlocksSaysHowManyMoved(): void
    {
        $document = BlockDocument::open($this->blocks, $this->fixture->blocks->types);
        $response = $this->post($this->body(['document' => $this->codec()->write($document->withBlocks(array_reverse($document->blocks)))]));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(['Saved “Opening hours”. 1 block was moved.'], $this->flash());
        self::assertSame(array_reverse($this->blocks), $this->page->translation('en-GB')?->blocks());
    }

    public function testAsksBeforeRemovingBlocks(): void
    {
        $document = BlockDocument::open($this->blocks, $this->fixture->blocks->types);
        $text = $this->codec()->write($document->withBlocks([$document->blocks[1]]));

        $html = (string) $this->post($this->body(['document' => $text]))->getBody();

        self::assertStringContainsString('<h3 id="document-confirm-title">Remove blocks from the page?</h3>', $html);
        self::assertStringContainsString('<li>block 1 (Heading): “Every day”</li>', $html);
        $token = DocumentConfirmation::token(BlockDocument::basis($this->blocks), $text);
        self::assertStringContainsString('<button type="submit" name="confirm" value="' . $token . '" class="button button--danger">Remove them and save</button>', $html);
        self::assertStringContainsString('id="document-confirm" role="group" aria-labelledby="document-confirm-title" tabindex="-1" autofocus', $html);
        self::assertSame($this->blocks, $this->page->translation('en-GB')?->blocks(), 'nothing saved yet');

        $response = $this->post($this->body(['document' => $text, 'confirm' => $token, 'op' => null]));
        self::assertSame(303, $response->getStatusCode());
        self::assertSame([$this->blocks[1]], $this->page->translation('en-GB')?->blocks());
    }

    public function testAsksBeforeSavingWhatCleaningTakesOutAndNeverStoresIt(): void
    {
        $text = str_replace('<p>From <strong>9</strong>.</p>', '<p>From <strong>9</strong>.</p><script>alert(1)</script>', $this->written());
        $html = (string) $this->post($this->body(['document' => $text]))->getBody();

        self::assertStringContainsString('<h3 id="document-confirm-title">Save without what can’t be kept?</h3>', $html);
        self::assertStringContainsString('<li>A script is taken out.</li>', $html);
        self::assertStringContainsString('>Take them out and save</button>', $html);
        self::assertStringNotContainsString('These blocks go:', $html);

        $this->post($this->body(['document' => $text, 'confirm' => DocumentConfirmation::token(BlockDocument::basis($this->blocks), $text), 'op' => null]));
        self::assertSame([$this->blocks[0], ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>From <strong>9</strong>.</p>']]], $this->page->translation('en-GB')?->blocks());
    }

    public function testADocumentWithoutNotationReplacesEveryBlockOnceConfirmed(): void
    {
        $html = (string) $this->post($this->body(['document' => "Plain words.\n\nA second paragraph."]))->getBody();
        self::assertStringContainsString('Replace every block of the page?', $html);
        self::assertStringContainsString('The document has no block notation, so saving it replaces every block', $html);
        self::assertStringContainsString('>Replace the blocks and save</button>', $html);

        $html = (string) $this->post($this->body(['document' => '  ']))->getBody();
        self::assertStringContainsString('The document is empty, so saving it removes every block of the page in this language.', $html);

        $token = DocumentConfirmation::token(BlockDocument::basis($this->blocks), "Plain words.\n\nA second paragraph.");
        $this->post($this->body(['document' => "Plain words.\r\n\r\nA second paragraph.\r\n", 'confirm' => $token]));
        self::assertSame([['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Plain words.</p><p>A second paragraph.</p>']]], $this->page->translation('en-GB')?->blocks());
    }

    public function testShowsWhatIsWrongWithTheDocumentAndKeepsTheText(): void
    {
        $response = $this->post($this->body(['document' => '[{"type": "heading"']));
        $html = (string) $response->getBody();

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('<li><a href="#page-document">Line 1: A block marker isn’t closed.</a></li>', $html);
        self::assertStringContainsString('<p>The document has 1 problem:</p>', $html);
        self::assertStringContainsString('aria-invalid="true"', $html);
        self::assertStringContainsString('>[{&quot;type&quot;: &quot;heading&quot;</textarea>', $html);
        self::assertStringContainsString('There is no preview while the page’s blocks have problems.', $html);
    }

    public function testRefusesASaveAgainstBlocksThatChangedSinceAndAFormThatWasCutOff(): void
    {
        $response = $this->post($this->body(['basis' => 'old']));
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('Nothing was saved: the page’s blocks were changed after you opened this document', (string) $response->getBody());

        $response = $this->handle($this->editor, 'POST', '/x', $this->body());
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Nothing was saved: the server received only part of the page', (string) $response->getBody());

        $response = $this->post($this->body(['document' => str_repeat('a', BlockDocument::MAX_LENGTH + 1)]));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('The document is longer than the 1000000 characters a page can have.', (string) $response->getBody());
        self::assertSame($this->blocks, $this->page->translation('en-GB')?->blocks());
    }

    public function testThePreviewShowsTheChangesWithoutSaving(): void
    {
        $document = BlockDocument::open($this->blocks, $this->fixture->blocks->types);
        $text = $this->codec()->write($document->withBlocks([$document->blocks[1]]));
        $html = (string) $this->post($this->body(['document' => $text, 'op' => 'preview']))->getBody();

        self::assertStringContainsString('The preview shows your changes. Save the page to keep them.', $html);
        self::assertStringContainsString('id="document-preview" aria-labelledby="document-preview-title" tabindex="-1" autofocus', $html);
        self::assertStringContainsString('<div class="block-editor__preview-content"><div class="block-rich-text"><p>From <strong>9</strong>.</p></div></div>', $html);
        self::assertStringNotContainsString('Every day', $html);
        self::assertStringNotContainsString('document-confirm', $html, 'the question comes with saving');

        $html = (string) $this->post($this->body(['document' => str_replace('"text": "Every day"', '"text": ""', $this->written()), 'op' => 'preview']))->getBody();
        self::assertStringContainsString('There is no preview while the page’s blocks have problems.', $html, 'a heading without text can’t be shown');
    }

    public function testTheBlockChecksAndTheFieldsSayWhatToFix(): void
    {
        $document = BlockDocument::open($this->blocks, $this->fixture->blocks->types);
        $text = str_replace('"text": "Every day"', '"text": ""', $this->codec()->write($document));
        $response = $this->post($this->body(['document' => $text]));
        self::assertSame(422, $response->getStatusCode());
        self::assertMatchesRegularExpression('/Line 1, block 1 \(Heading\): [^<]+/', (string) $response->getBody());

        $response = $this->post($this->body(['title' => str_repeat('a', 300)]));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Title must be', (string) $response->getBody());
    }

    public function testSwitchingEditorsAsksFirstWhenSomethingChanged(): void
    {
        $response = $this->post($this->body(['op' => 'switch:blocks']));
        self::assertSame('/admin/pages/' . $this->page->id() . '?editor=blocks', $response->getHeaderLine('Location'));

        $html = (string) $this->post($this->body(['op' => 'switch:blocks', 'title' => 'Changed']))->getBody();
        self::assertStringContainsString('<p id="editor-switch-title"><strong>You have changes that aren’t saved yet.</strong> Save them before you edit the page as Blocks, or leave them out.</p>', $html);
        self::assertStringContainsString('<button type="submit" name="then" value="blocks">Save, then edit as Blocks</button>', $html);
        self::assertStringContainsString('<a href="/admin/pages/' . $this->page->id() . '?editor=blocks">Edit as Blocks without saving: your changes are lost</a>', $html);
        self::assertStringContainsString('id="editor-switch" role="group" aria-labelledby="editor-switch-title" tabindex="-1" autofocus', $html);

        $html = (string) $this->post($this->body(['op' => 'switch:blocks', 'document' => '[]']))->getBody();
        self::assertStringContainsString('You have changes that aren’t saved yet.', $html, 'a changed document');

        self::assertStringContainsString('That editor is turned off on this site. Nothing was changed.', (string) $this->post($this->body(['op' => 'switch:nothing']))->getBody());

        $response = $this->post($this->body(['then' => 'blocks', 'title' => 'Saved first']));
        self::assertSame('/admin/pages/' . $this->page->id() . '?editor=blocks', $response->getHeaderLine('Location'));
        self::assertSame('Saved first', $this->page->translation('en-GB')?->title());
    }

    public function testTheTextOnlyEditorWarnsBeforeWritingAndAgainBeforeLosingFormatting(): void
    {
        $this->fixture->documentEditors = PageEditors::core($this->fixture->blocks->types);
        $this->fixture->pages->editor()->save($this->page, 'en-GB', new PageContent('Opening hours', summary: 'When we are open.', blocks: [
            ...$this->blocks,
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Say <span lang="fr">bonjour</span>.</p>']],
        ]));
        $saved = $this->page->translation('en-GB')?->blocks() ?? [];
        $html = (string) $this->handle($this->editor, 'GET', '/x', [], 'text')->getBody();

        self::assertStringContainsString('<p class="document-editor__notice" id="page-document-notice"><strong>The text-only editor doesn’t support text formats such as bold, colours or the language of a phrase. Any text block or table you change here loses its formatting. To keep it, use Blocks, HTML or Markdown.</strong></p>', $html);
        self::assertStringContainsString('aria-describedby="page-document-notice page-document-hint"', $html);
        self::assertStringContainsString('<input type="hidden" name="labels" value="en-GB">', $html);
        self::assertStringContainsString('<li><strong aria-current="true">Text only (no formatting)</strong></li>', $html);

        $codec = new TextCodec($this->fixture->blocks->types);
        $written = $codec->write(BlockDocument::open($saved, $this->fixture->blocks->types));
        $text = str_replace(['From 9.', 'Say bonjour.'], ['From 10.', 'Say hello.'], $written);
        $html = (string) $this->handle($this->editor, 'POST', '/x', $this->body(['document' => $text, 'basis' => BlockDocument::basis($saved), 'labels' => 'en-GB']) + [PageEditorScreen::FORM_END => '1'], 'text')->getBody();

        self::assertStringContainsString('<h3 id="document-confirm-title">Save without the formatting?</h3>', $html);
        self::assertStringContainsString('<li>block 2 (Text) loses: bold</li>', $html);
        self::assertStringContainsString('These blocks also lose the language of a phrase (lang), so screen readers may read those words in the wrong voice:</strong></p>', $html);
        self::assertStringContainsString('<li>block 3 (Text)</li>', $html);
        self::assertStringContainsString('>Save without the formatting</button>', $html);

        $unchanged = $this->handle($this->editor, 'POST', '/x', $this->body(['document' => $written, 'basis' => BlockDocument::basis($saved), 'labels' => 'en-GB']) + [PageEditorScreen::FORM_END => '1'], 'text')->getHeaderLine('Location');
        self::assertSame('/admin/pages/' . $this->page->id() . '/as/text', $unchanged, 'an unchanged document asks nothing');
        self::assertSame($saved, $this->page->translation('en-GB')?->blocks(), 'and keeps every block’s formatting');
    }

    public function testEachCoreEditorFollowsItsSettingAlsoWhileSomebodyIsWriting(): void
    {
        $this->fixture->documentEditors = PageEditors::core($this->fixture->blocks->types);
        $settings = $this->fixture->pages->database->settings();
        foreach (['html' => PageEditors::HTML, 'markdown' => PageEditors::MARKDOWN, 'text' => PageEditors::TEXT] as $name => $setting) {
            $settings->set($setting, '1');
            $html = (string) $this->handle($this->editor, 'GET', '/x', [], $name)->getBody();
            self::assertStringContainsString('<textarea class="document-editor__text" id="page-document" name="document"', $html, $name . ' is on');
            preg_match('~<textarea[^>]*>(.*?)</textarea>~s', $html, $text);
            $written = html_entity_decode($text[1] ?? '', ENT_QUOTES | ENT_HTML5);

            // Turned off while somebody writes in it: their save is refused and their text shown back to copy.
            $settings->set($setting, '0');
            $response = $this->handle($this->editor, 'POST', '/x', $this->body(['document' => $written . "\n\nMy new words.", 'labels' => 'en-GB']) + [PageEditorScreen::FORM_END => '1'], $name);
            self::assertSame(409, $response->getStatusCode(), $name);
            self::assertStringContainsString('My new words.</textarea>', (string) $response->getBody());
            self::assertSame($this->blocks, $this->page->translation('en-GB')?->blocks(), 'nothing saved');

            // Turned off: opening it goes to the blocks, and the Edit as group leaves it out.
            $response = $this->handle($this->editor, 'GET', '/x', [], $name);
            self::assertSame([303, '/admin/pages/' . $this->page->id()], [$response->getStatusCode(), $response->getHeaderLine('Location')], $name);
            self::assertStringNotContainsString('value="switch:' . $name . '"', (string) $this->fixture->handle($this->fixture->editorHandler(), $this->editor, 'GET', '/admin/pages/x?editor=blocks', id: (int) $this->page->id())->getBody());
            $settings->set($setting, '1');
        }
    }

    public function testWorksInTheSitesOtherLanguages(): void
    {
        $response = $this->handle($this->editor, 'POST', '/x?locale=pt-PT', ['document' => '', 'title' => 'Horário', 'basis' => BlockDocument::basis([])] + $this->body() + [PageEditorScreen::FORM_END => '1']);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());

        self::assertSame('/admin/pages/' . $this->page->id() . '/as/test?locale=pt-PT', $response->getHeaderLine('Location'));
        self::assertSame([], $this->page->translation('pt-PT')?->blocks());
        self::assertSame('/admin/pages/' . $this->page->id() . '/as/test?locale=pt-PT', PageDocumentHandler::path((int) $this->page->id(), 'test', 'pt-PT', 'en-GB'));
    }

    private function codec(): JsonDocumentCodec
    {
        return new JsonDocumentCodec($this->fixture->blocks->types);
    }

    private function written(): string
    {
        return $this->codec()->write(BlockDocument::open($this->blocks, $this->fixture->blocks->types));
    }

    /**
     * @return list<string>
     */
    private function flash(): array
    {
        /** @var list<string> */
        return Text::of(array_map(strval(...), Flash::take($this->fixture->session)));
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function body(array $changes = []): array
    {
        return array_filter($changes + [
            'op' => 'save',
            'title' => 'Opening hours',
            'slug' => $this->page->translation('en-GB')?->slug() ?? '',
            'layout' => 'default',
            'visibility' => 'public',
            'summary' => 'When we are open.',
            'seo_title' => '',
            'description' => '',
            'canonical_url' => '',
            'document' => $this->written(),
            'basis' => BlockDocument::basis($this->blocks),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function get(User $user): string
    {
        return (string) $this->handle($user, 'GET')->getBody();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): ResponseInterface
    {
        return $this->handle($this->editor, 'POST', '/x', $body + [PageEditorScreen::FORM_END => '1']);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handle(User $user, string $method, string $path = '/x', array $body = [], ?string $editor = 'test'): ResponseInterface
    {
        $request = $this->fixture->admin->request($user, $method, $path, $body, $this->fixture->session)->withAttribute('id', (string) $this->page->id());

        return $this->fixture->documentHandler()->handle($editor === null ? $request : $request->withAttribute(PageDocumentHandler::EDITOR_ATTRIBUTE, $editor));
    }
}
