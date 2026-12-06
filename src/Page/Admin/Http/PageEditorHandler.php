<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Http;

use SightPress\Core\Template\Message;
use SightPress\Core\Page\Admin\Document\EditorSwitch;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Page\Admin\Editor\PageSaving;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Assistant\Contract\AssistantInsert;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Http\Upload\ServerLimitsCheck;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\BlockOperation;
use SightPress\Core\Page\Admin\Editor\PageEditorScreen;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\Revision\RevisionHistory;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\Authorizer;
use SightPress\Core\Rbac\Contract\PageAction;
use SightPress\Core\Tenant\Site;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * `/admin/pages/{id}`: the page editor. "Save page" writes a revision; the buttons that add, move or remove blocks
 * (`op`) change the form without saving and say what changed in the live region, with focus on the block, or on
 * the same button where it moved. "Update the preview" (`op=preview`) only shows the form again with the search
 * result preview and the rich text previews up to date. `?locale=` edits another of the site's languages.
 */
final readonly class PageEditorHandler implements RequestHandlerInterface
{
    public function __construct(
        private AdminScreens $screens,
        private PageAdmin $admin,
        private PageEditorScreen $screen,
        private BlockData $data,
        private BlockOperation $operations,
        private Authorizer $authorizer,
        private Site $site,
        private RevisionHistory $history,
        private PageSaving $saving,
        private PageEditors $editors,
    ) {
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
        if (!is_string($locale) || !in_array($locale, $this->site->locales, true)) {
            throw new HttpNotFoundException($request, 'This site isn’t written in that language.');
        }
        $session = Session::fromRequest($request);
        if ($request->getMethod() !== 'POST') {
            $query = $request->getQueryParams();
            if (($query['editor'] ?? null) === PageEditors::BLOCKS) {
                $this->editors->remember($session, PageEditors::BLOCKS);
            }
            $remembered = $this->editors->remembered($session);
            if ($remembered !== null && array_diff(array_keys($query), ['locale']) === [] && !$session->has(AssistantInsert::SESSION) && $this->authorizer->can($actor, PageAction::Edit->value, $page)) {
                return $this->screens->redirect($request, PageDocumentHandler::path((int) $page->id(), $remembered->name, $locale, $this->site->defaultLocale));
            }
            $form = $this->screen->saved($locale, $page);
            $blocks = $page->translation($locale)?->blocks() ?? [];
            $version = $this->version($request, $page, $locale);
            if ($version !== null) {
                $blocks = $version;
                Flash::add(Session::fromRequest($request), 'The editor shows the older or proposed version you chose. Nothing changes until you save.');
            }
            $inserted = AssistantInsert::take(Session::fromRequest($request), $request->getUri()->getPath());
            if ($inserted !== null && in_array($inserted['field'], PageEditorScreen::SUGGESTED_FIELDS, true)) {
                $form = $form->withValues([$inserted['field'] => $inserted['text']]);
            } elseif ($inserted !== null && $inserted['field'] === 'blocks') {
                $blocks = [...$blocks, ...self::draftedBlocks($inserted['text'])];
            }

            return $this->screen->render($request, $page, $locale, $form, $blocks);
        }
        if (!$this->authorizer->can($actor, PageAction::Edit->value, $page)) {
            throw new HttpForbiddenException($request, 'You can’t change this page now.');
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (($body[PageEditorScreen::FORM_END] ?? null) !== '1') {
            return $this->cutOff($request, $page, $locale);
        }
        $this->editors->remember($session, PageEditors::BLOCKS);
        $blocks = $this->data->read($body['blocks'] ?? []);
        $op = is_string($body['op'] ?? null) ? $body['op'] : 'save';
        if (str_starts_with($op, EditorSwitch::OP)) {
            $saved = $page->translation($locale)?->blocks() ?? [];
            $changed = $this->saving->fieldsChanged($this->screen->saved($locale, $page), $body) || $blocks !== $this->data->read($this->data->form($saved));

            return $this->switch($request, $page, $locale, $body, $blocks, substr($op, strlen(EditorSwitch::OP)), $changed);
        }
        if ($op !== 'save') {
            return $this->change($request, $page, $locale, $body, $blocks, $op);
        }

        $outcome = $this->saving->save($actor, $page, $locale, $body, $blocks);
        if ($outcome->saved === null) {
            return $this->screen->render($request, $page, $locale, $outcome->form, $blocks, $outcome->blockErrors, status: 422);
        }

        return $this->screens->redirect($request, EditorSwitch::after($this->editors, $body, (int) $page->id(), $locale, $this->site->defaultLocale) ?? PageAdmin::editPath((int) $page->id()) . ($locale === $this->site->defaultLocale ? '' : '?locale=' . rawurlencode($locale)), $outcome->saved);
    }

    /**
     * "Edit as …": goes to the other editor when nothing was changed, and asks first when something was.
     *
     * @param array<array-key, mixed>                                             $body
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    private function switch(ServerRequestInterface $request, Page $page, string $locale, array $body, array $blocks, string $target, bool $changed): ResponseInterface
    {
        $switch = EditorSwitch::to($this->editors, $target, (int) $page->id(), $locale, $this->site->defaultLocale);
        $form = $this->screen->form($locale, $page, PageEditorScreen::mediaId($body['social_image'] ?? null));
        $form = $form->withValues(self::values($form, $body));
        if ($switch === null) {
            Flash::add(Session::fromRequest($request), 'That editor is turned off on this site. Nothing was changed.');

            return $this->screen->render($request, $page, $locale, $form, $blocks);
        }
        if (!$changed) {
            return $this->screens->redirect($request, $switch->url);
        }

        return $this->screen->render($request, $page, $locale, $form, $blocks, focus: EditorSwitch::ID, switch: $switch);
    }

    /**
     * A form that arrived without its last field: the server kept only part of it. Nothing is changed, not even by
     * the buttons that add or move blocks (they would show a page with blocks missing, which a save would keep), and
     * the editor shows the stored page again with the reason.
     */
    private function cutOff(ServerRequestInterface $request, Page $page, string $locale): ResponseInterface
    {
        return $this->screen->render(
            $request,
            $page,
            $locale,
            $this->screen->saved($locale, $page),
            $page->translation($locale)?->blocks() ?? [],
            ['/blocks' => new Message(
                'Nothing was saved: the server received only part of the page, because it takes at most {vars} fields from a form (the server setting max_input_vars) and this page has more. The editor shows the page as it was last saved, so your latest changes are lost. Ask whoever runs the server to raise max_input_vars to at least {needed}.',
                ['vars' => (string) (int) ini_get('max_input_vars'), 'needed' => (string) ServerLimitsCheck::RECOMMENDED_INPUT_VARS],
            )],
            status: 422,
        );
    }

    /**
     * The blocks of the version asked for with `?version=`, to start from instead of the page's own.
     *
     * @return list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}>|null
     */
    private function version(ServerRequestInterface $request, Page $page, string $locale): ?array
    {
        $number = $request->getQueryParams()['version'] ?? null;
        $version = is_string($number) && preg_match('/^[1-9]\d{0,8}$/', $number) === 1 ? $this->history->version($page, $locale, (int) $number) : null;
        $translation = $version === null ? null : RevisionHistory::translation($version->revision, $locale);

        return $translation === null || !is_array($translation['blocks'] ?? null) ? null : $this->data->read($translation['blocks']);
    }

    /**
     * @param array<array-key, mixed>                                             $body
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    private function change(ServerRequestInterface $request, Page $page, string $locale, array $body, array $blocks, string $op): ResponseInterface
    {
        $form = $this->screen->form($locale, $page, PageEditorScreen::mediaId($body['social_image'] ?? null));
        $form = $form->withValues(self::values($form, $body));
        if ($op === 'preview') {
            Flash::add(Session::fromRequest($request), 'The previews show your changes. Save the page to keep them.');

            return $this->screen->render($request, $page, $locale, $form, $blocks, focus: 'search-preview');
        }
        $types = $body['add_type'] ?? [];
        [, $pointer] = array_pad(explode(':', $op, 2), 2, '');
        $addType = is_array($types) && is_string($types[$pointer] ?? null) ? $types[$pointer] : null;
        $result = $this->operations->apply($locale, $blocks, $op, $addType);
        if ($result === null) {
            Flash::add(Session::fromRequest($request), 'That button no longer matches the page. Nothing was changed; try again.');

            return $this->screen->render($request, $page, $locale, $form, $blocks);
        }
        Flash::add(Session::fromRequest($request), $result->message);

        return $this->screen->render($request, $page, $locale, $form, $result->blocks, focus: $result->focus, confirm: $result->confirm);
    }

    /**
     * The form's fields as sent, for showing them again without checking them.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<string, string>
     */
    public static function values(Form $form, array $body): array
    {
        $values = [];
        foreach ($form->fields() as $field) {
            $value = $body[$field->name] ?? '';
            $values[$field->name] = is_string($value) ? $value : '';
        }

        return $values;
    }

    /**
     * The blocks of an AI assistant draft (already checked by its task): headings and rich text only, the rest left
     * out; the editor checks them again when the page is saved.
     *
     * @return list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}>
     */
    private static function draftedBlocks(string $json): array
    {
        $decoded = json_decode($json, true);
        $blocks = [];
        foreach (is_array($decoded) ? $decoded : [] as $block) {
            if (is_array($block) && in_array($block['type'] ?? null, ['heading', 'rich_text'], true) && is_array($block['data'] ?? null)) {
                /** @var array<string, mixed> $data */
                $data = $block['data'];
                $blocks[] = ['type' => $block['type'], 'version' => 1, 'data' => $data];
            }
        }

        return $blocks;
    }
}
