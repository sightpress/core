<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Http\Upload\ServerLimitsCheck;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentAssembler;
use SightPress\Core\Page\Admin\Document\DocumentConfirmation;
use SightPress\Core\Page\Admin\Document\DocumentEditor;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\DocumentText;
use SightPress\Core\Page\Admin\Document\DocumentView;
use SightPress\Core\Page\Admin\Document\EditorSwitch;
use SightPress\Core\Page\Admin\Document\LabelledCodec;
use SightPress\Core\Page\Admin\Document\LossyCodec;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Page\Admin\Editor\PageEditorScreen;
use SightPress\Core\Page\Admin\Editor\PageSaving;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\Authorizer;
use SightPress\Core\Rbac\Contract\PageAction;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Site;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * `/admin/pages/{id}/as/{editor}`: the page editor with the page's blocks as one document in an optional editor (HTML,
 * Markdown or text only; page-editors.md, ADR-0095). The fields about the page are the same as in the block view. The
 * document is read back into blocks when it is saved ({@see DocumentAssembler}); saving one that removes blocks, or
 * replaces them all, asks first. A save against blocks that changed since the document was opened, or after the editor
 * was turned off, is refused with the text shown again to be copied. "Update the preview" shows the page as it would
 * be saved, without saving. Needs the same permissions as the block view; turned-off editors go to the block view.
 */
final readonly class PageDocumentHandler implements RequestHandlerInterface
{
    public const string EDITOR_ATTRIBUTE = 'editor';

    public function __construct(
        private AdminScreens $screens,
        private PageAdmin $admin,
        private PageEditorScreen $screen,
        private PageEditors $editors,
        private DocumentAssembler $assembler,
        private PageSaving $saving,
        private BlockTypeCatalogue $types,
        private Authorizer $authorizer,
        private Site $site,
    ) {
    }

    public static function path(int $page, string $editor, string $locale, string $defaultLocale): string
    {
        return PageAdmin::editPath($page) . '/as/' . $editor . ($locale === $defaultLocale ? '' : '?locale=' . rawurlencode($locale));
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!PageListHandler::mayUse($actor)) {
            throw new HttpForbiddenException($request);
        }
        $page = $this->admin->page($request);
        if (!$this->authorizer->can($actor, PageAction::View->value, $page)) {
            throw new HttpNotFoundException($request, 'There is no page with that number.');
        }
        $locale = $request->getQueryParams()['locale'] ?? $this->site->defaultLocale;
        $name = $request->getAttribute(self::EDITOR_ATTRIBUTE);
        if (!is_string($locale) || !in_array($locale, $this->site->locales, true) || !is_string($name) || !$this->editors->exists($name)) {
            throw new HttpNotFoundException($request, 'There is no such editor for this page.');
        }
        $blockView = PageAdmin::editPath((int) $page->id()) . ($locale === $this->site->defaultLocale ? '' : '?locale=' . rawurlencode($locale));
        if (!$this->authorizer->can($actor, PageAction::Edit->value, $page)) {
            if ($request->getMethod() === 'POST') {
                throw new HttpForbiddenException($request, 'You can’t change this page now.');
            }

            return $this->screens->redirect($request, $blockView);
        }
        $editor = $this->editors->get($name);
        $labels = self::labels($request);
        $codec = $editor === null ? null : ($editor->codec instanceof LabelledCodec ? $editor->codec->inLanguage($labels) : $editor->codec);
        $saved = $page->translation($locale)?->blocks() ?? [];
        $opened = BlockDocument::open($saved, $this->types);
        if ($request->getMethod() !== 'POST') {
            if ($editor === null) {
                return $this->screens->redirect($request, $blockView, 'That editor is turned off on this site, so the page is shown as blocks.');
            }
            $this->editors->remember(Session::fromRequest($request), $editor->name);

            return $this->screen->render($request, $page, $locale, $this->screen->saved($locale, $page), $saved, document: new DocumentView($editor, ($codec ?? $editor->codec)->write($opened), $opened->basis, preview: $this->screen->preview($locale, $saved, $request), labels: $editor->codec instanceof LabelledCodec ? $labels : null));
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $text = is_string($body[DocumentView::FIELD] ?? null) ? $body[DocumentView::FIELD] : '';
        $form = $this->screen->form($locale, $page, PageEditorScreen::mediaId($body['social_image'] ?? null));
        $form = $form->withValues(PageEditorHandler::values($form, $body));
        if ($editor === null) {
            return $this->screen->render($request, $page, $locale, $form, $saved, status: 409, document: new DocumentView($this->editors->named($name) ?? throw new \LogicException('The editor is gone.'), $text, $opened->basis, [new DocumentProblem(0, new Message('Nothing was saved: this editor was turned off while you were writing. Copy your text from the box below, then open the page in another editor.'))], refused: true));
        }
        $this->editors->remember(Session::fromRequest($request), $editor->name);
        $basis = is_string($body[DocumentView::BASIS] ?? null) ? $body[DocumentView::BASIS] : $opened->basis;
        $codec = $codec ?? $editor->codec;
        $written = $editor->codec instanceof LabelledCodec ? $labels : null;
        $view = static fn (array $problems = [], array $removed = [], ?DocumentConfirmation $confirm = null, ?string $preview = null): DocumentView => self::view($editor, $text, $basis, $problems, $removed, $confirm, $preview, $written);
        if (($body[PageEditorScreen::FORM_END] ?? null) !== '1') {
            return $this->screen->render($request, $page, $locale, $form, $saved, status: 422, document: $view([new DocumentProblem(0, new Message(
                'Nothing was saved: the server received only part of the page, because it takes at most {vars} fields from a form (the server setting max_input_vars). Ask whoever runs the server to raise max_input_vars to at least {needed}.',
                ['vars' => (string) (int) ini_get('max_input_vars'), 'needed' => (string) ServerLimitsCheck::RECOMMENDED_INPUT_VARS],
            ))]));
        }
        $op = is_string($body['op'] ?? null) ? $body['op'] : 'save';
        $normalised = DocumentText::normalise($text);
        if (str_starts_with($op, EditorSwitch::OP)) {
            $changed = $this->saving->fieldsChanged($this->screen->saved($locale, $page), $body) || $normalised !== DocumentText::normalise($codec->write($opened));
            $switch = EditorSwitch::to($this->editors, substr($op, strlen(EditorSwitch::OP)), (int) $page->id(), $locale, $this->site->defaultLocale);
            if ($switch === null) {
                Flash::add(Session::fromRequest($request), 'That editor is turned off on this site. Nothing was changed.');

                return $this->screen->render($request, $page, $locale, $form, $saved, document: $view());
            }

            return $changed
                ? $this->screen->render($request, $page, $locale, $form, $saved, focus: EditorSwitch::ID, document: $view(), switch: $switch)
                : $this->screens->redirect($request, $switch->url);
        }
        if (($body[DocumentView::BASIS] ?? null) !== $opened->basis) {
            return $this->screen->render($request, $page, $locale, $form, $saved, status: 409, document: $view([new DocumentProblem(0, new Message('Nothing was saved: the page’s blocks were changed after you opened this document, here or in another window. Your text is still in the box below: copy what you need, then open the page again to see the latest version.'))]));
        }
        if (mb_strlen($normalised) > BlockDocument::MAX_LENGTH) {
            return $this->screen->render($request, $page, $locale, $form, $saved, status: 422, document: $view([new DocumentProblem(0, new Message('The document is longer than the {max} characters a page can have. Split it into more pages.', ['max' => BlockDocument::MAX_LENGTH]))]));
        }
        $read = $codec->read($normalised, $opened);
        $assembly = $this->assembler->assemble($read, $opened, $codec);
        if (!$assembly->isValid()) {
            return $this->screen->render($request, $page, $locale, $form, $saved, status: 422, document: $view($assembly->problems, $read->removed));
        }
        if ($op === 'preview') {
            Flash::add(Session::fromRequest($request), 'The preview shows your changes. Save the page to keep them.');

            return $this->screen->render($request, $page, $locale, $form, $saved, focus: 'document-preview', document: $view([], $read->removed, null, $this->screen->preview($locale, $assembly->blocks, $request)));
        }
        $token = DocumentConfirmation::token($opened->basis, $text);
        [$lost, $lang] = $codec instanceof LossyCodec ? $codec->losses($opened, $assembly) : [[], []];
        if (($assembly->needsConfirmation() || $read->removed !== [] || $lost !== [] || $lang !== []) && !hash_equals($token, is_string($body[DocumentView::CONFIRM] ?? null) ? $body[DocumentView::CONFIRM] : '')) {
            return $this->screen->render($request, $page, $locale, $form, $saved, focus: DocumentConfirmation::ID, document: $view([], [], new DocumentConfirmation($assembly->removed, $assembly->replaced, $token, $read->removed, $lost, $lang)));
        }
        $outcome = $this->saving->save($actor, $page, $locale, $body, $assembly->blocks);
        if ($outcome->saved === null) {
            $problems = [];
            foreach ($outcome->blockErrors as $pointer => $message) {
                $problems[] = $assembly->problemAt($pointer, Message::of($message));
            }

            return $this->screen->render($request, $page, $locale, $outcome->form, $saved, status: 422, document: $view($problems, $read->removed));
        }
        $message = $assembly->moved === 0 ? $outcome->saved : new Message('{saved} {moved, plural, one {# block was moved.} other {# blocks were moved.}}', ['saved' => $outcome->saved, 'moved' => $assembly->moved]);

        return $this->screens->redirect($request, EditorSwitch::after($this->editors, $body, (int) $page->id(), $locale, $this->site->defaultLocale) ?? self::path((int) $page->id(), $editor->name, $locale, $this->site->defaultLocale), $message);
    }

    /**
     * @param array<array-key, mixed> $problems
     * @param array<array-key, mixed> $removed
     */
    private static function view(DocumentEditor $editor, string $text, string $basis, array $problems, array $removed, ?DocumentConfirmation $confirm, ?string $preview, ?string $labels): DocumentView
    {
        /** @var list<DocumentProblem> $problems */
        /** @var list<Message> $removed */
        return new DocumentView($editor, $text, $basis, $problems, $removed, $confirm, $preview, labels: $labels);
    }

    /**
     * The language of the words in the document: the one the form carries, or the person's admin language.
     */
    private static function labels(ServerRequestInterface $request): string
    {
        $body = $request->getParsedBody();
        $posted = is_array($body) ? ($body[DocumentView::LABELS] ?? null) : null;
        if (is_string($posted) && preg_match('/^[a-z]{2,3}(?:-[A-Z]{2}|-\d{3})?$/', $posted) === 1) {
            return $posted;
        }

        return Viewer::fromRequest($request, new Viewer('en-GB', 'UTC'))->locale;
    }
}
