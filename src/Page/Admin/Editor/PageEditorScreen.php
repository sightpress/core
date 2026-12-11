<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use SightPress\Core\Template\LanguageName;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Block\Contract\PlaceholderPage;
use SightPress\Core\Block\Contract\TextDetails;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Block\Contract\BlockContexts;
use SightPress\Core\Block\Contract\BlockRenderer;
use SightPress\Core\Block\Contract\BlockValidator;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Module\Block\BlockContext;
use SightPress\Core\Block\Contract\BlockSchema;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Infrastructure\Assistant\AssistantAccess;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Page\Admin\Document\DocumentProblem;
use SightPress\Core\Page\Admin\Document\DocumentView;
use SightPress\Core\Page\Admin\Document\EditorSwitch;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Page\Admin\Http\PageDocumentHandler;
use SightPress\Core\Page\Admin\Http\PageOperationsHandler;
use SightPress\Core\Page\Admin\Http\PagePurgeHandler;
use SightPress\Core\Page\Admin\Http\PageRevisionsHandler;
use SightPress\Core\Page\Admin\Http\PageScheduleHandler;
use SightPress\Core\Page\Admin\Http\PageTranslationHandler;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Admin\PageRow;
use SightPress\Core\Page\Admin\PageRows;
use SightPress\Core\Page\Contract\PageTransition;
use SightPress\Core\Page\Contract\PublishReport;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageAddresses;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Page\PageShift;
use SightPress\Core\Page\Publish\PublishChecker;
use SightPress\Core\Page\Schedule\LocalTime;
use SightPress\Core\Page\Schedule\PageSchedule;
use SightPress\Core\Page\Workflow\PageWorkflow;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\Authorizer;
use SightPress\Core\Rbac\Contract\PageAction;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tenant\LocaleCode;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Site\Contract\SiteVisibility;
use SightPress\Core\Search\Contract\SearchPage;
use SightPress\Core\Tenant\EnabledModules;
use SightPress\Core\Tenant\Site;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Renders the page editor (`/admin/pages/{id}`): what the page is about, its search & AI fields with a text-only
 * preview of the search result, its blocks, the publish checks of the saved page and the workflow buttons the
 * person may use; then copying the page, its place in the site (buttons that move it one step and a "Move to" list)
 * and, for a page in the trash, deleting it for good. People who may see the page but not change it now get the
 * same screen without the form.
 */
final readonly class PageEditorScreen
{
    /** The fields an AI assistant Suggest button can fill (when the assistant is on and its task is there). */
    public const array SUGGESTED_FIELDS = ['summary', 'seo_title', 'description'];

    /** Choices of the share image are `media-12`: a select's values can't be bare numbers. */
    public const string MEDIA_PREFIX = 'media-';

    /** Values of the "Who can read this page" field. */
    public const string EVERYONE = 'public';
    public const string MEMBERS = 'members';

    /**
     * The page form's last field. PHP keeps only the first `max_input_vars` fields of a form and drops the rest
     * without a word, so a form that arrives without it was cut off and is refused (ADR-0093).
     */
    public const string FORM_END = 'form_end';

    /** The checkbox shown while the site's search module is on (SR-1). */
    public const string EXCLUDE_FROM_SEARCH = 'exclude_from_site_search';

    private const string SEARCH_MODULE = SearchPage::MODULE;

    public function __construct(
        private AdminScreens $screens,
        private PageAdmin $admin,
        private PageAddresses $addresses,
        private PageWorkflow $workflow,
        private PublishChecker $checks,
        private Authorizer $authorizer,
        private BlockFormView $view,
        private BlockTypeCatalogue $types,
        private BlockValidator $validator,
        private BlockRenderer $renderer,
        private BlockContexts $contexts,
        private MediaChoices $media,
        private Site $site,
        private SiteSettings $settings,
        private EnabledModules $modules,
        private AssistantAccess $assistant,
        private TextDetails $details,
        private PageEditors $editors,
        private PageRows $rows,
        private PageRepository $pages,
    ) {
    }

    /**
     * The fields about the page, with ids that the publish checks link to (`en-gb-title`, `en-gb-description` …).
     * The share image is only offered when the media library has pictures.
     */
    public function form(string $locale, Page $page, ?int $socialImage = null): Form
    {
        $length = self::length(...);
        $details = new Callback(function (mixed $value, ExecutionContextInterface $context): void {
            $unknown = is_string($value) ? $this->details->unknownIn($value) : null;
            if ($unknown !== null) {
                $context->buildViolation('{{ detail }} isn’t a detail that can be used here. Choose one with “Insert detail”, or write it in another way.')->setParameter('{{ detail }}', $unknown)->addViolation();
            }
        });
        $parent = $page->parent()?->translation($locale);

        $images = self::prefixed($this->media->for(BlockSchema::FORMAT_IMAGE, $socialImage));

        $fields = [
            new Field('title', 'Title', hint: 'Shown at the top of the page, in the browser tab and in menus.', constraints: [$length(PageContent::TITLE_MAX_LENGTH)]),
            new Field('slug', 'Address', hint: new Message('The last part of the page’s web address, after {path}. Lower-case letters a to z, digits and hyphens. Leave it empty to make one from the title. Pages below this one move with it.', ['path' => $parent === null ? 'the site’s address' : '/' . $parent->path() . '/']), required: false),
            new Field('layout', 'Layout', FieldType::Select, choices: $this->admin->layouts($page->layout())),
            new Field('visibility', 'Who can read this page', FieldType::Radios, hint: SiteVisibility::isMembersOnly($this->settings) ? 'The whole site is for members only, so only people who are signed in can read it, whatever you choose here.' : 'Pages for members only are left out of search engines, the sitemap and llms.txt. People who aren’t signed in are asked to sign in.', choices: [
                self::EVERYONE => 'Everyone',
                self::MEMBERS => 'Members only: people with an account on the site, once they sign in',
            ]),
            new Field('summary', 'Summary', FieldType::Textarea, hint: 'One or two sentences about the page. Shown in lists of pages and read by AI search engines.', required: false, constraints: [$length(PageContent::SUMMARY_MAX_LENGTH)]),
            new Field('seo_title', 'Title in search results', hint: 'Only when it should differ from the title. Leave it empty to use the title.', required: false, constraints: [$length(PageContent::SEO_TITLE_MAX_LENGTH), $details]),
            new Field('description', 'Description for search engines', FieldType::Textarea, hint: new Message('One or two sentences. Search engines show about {max} characters.', ['max' => (string) PublishChecker::DESCRIPTION_MAX]), required: false, constraints: [$length(PageContent::DESCRIPTION_MAX_LENGTH), $details]),
        ];
        if ($images !== []) {
            $fields[] = new Field('social_image', 'Picture shown when the page is shared', FieldType::Select, hint: 'Leave it empty to use the site’s share image.', required: false, choices: $images);
        }
        $fields = [
            ...$fields,
            new Field('noindex', 'Ask search engines and AI search engines not to list this page', FieldType::Checkbox, hint: 'It is then also left out of the sitemap and llms.txt.', required: false),
            new Field('canonical_url', 'Address of the original', FieldType::Url, hint: 'Only when this page is a copy of a page on another site: its full address, starting with https://.', required: false, constraints: [$length(PageContent::CANONICAL_MAX_LENGTH)]),
        ];
        if ($this->modules->has(self::SEARCH_MODULE)) {
            $fields[] = new Field(self::EXCLUDE_FROM_SEARCH, 'Leave this page out of the site’s own search', FieldType::Checkbox, hint: 'People searching this site won’t find it. Search engines still can, unless you also ask them not to list it.', required: false);
        }

        return Form::create(strtolower($locale), ...$fields);
    }

    /**
     * The form filled with the page's saved content in the locale.
     */
    public function saved(string $locale, Page $page): Form
    {
        $translation = $page->translation($locale);
        $form = $this->form($locale, $page, $translation?->socialImage());

        $visibility = $page->isPublic() ? self::EVERYONE : self::MEMBERS;

        return $form->withValues($translation === null ? ['layout' => $page->layout(), 'visibility' => $visibility] : [
            'title' => $translation->title(),
            'slug' => $translation->slug(),
            'layout' => $page->layout(),
            'visibility' => $visibility,
            'summary' => $translation->summary() ?? '',
            'seo_title' => $translation->seoTitle() ?? '',
            'description' => $translation->description() ?? '',
            'social_image' => $translation->socialImage() === null ? '' : self::MEDIA_PREFIX . $translation->socialImage(),
            'noindex' => $translation->isNoindex() ? '1' : '',
            'canonical_url' => $translation->canonicalUrl() ?? '',
            self::EXCLUDE_FROM_SEARCH => $translation->isExcludedFromSiteSearch() ? '1' : '',
        ]);
    }

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     * @param array<string, string|Message>                                            $blockErrors pointer => message
     */
    public function render(
        ServerRequestInterface $request,
        Page $page,
        string $locale,
        Form $form,
        array $blocks,
        array $blockErrors = [],
        ?string $focus = null,
        ?PublishReport $refused = null,
        int $status = 200,
        ?TableConfirmation $confirm = null,
        ?DocumentView $document = null,
        ?EditorSwitch $switch = null,
    ): ResponseInterface {
        $actor = Actor::fromRequest($request);
        $editable = $this->authorizer->can($actor, PageAction::Edit->value, $page);
        $uri = $request->getUri();
        $baseUrl = $uri->getScheme() . '://' . $uri->getAuthority();
        $editor = $document === null
            ? $this->view->build($locale, $blocks, $blockErrors, $editable ? $this->previews($blocks, $this->previewContext($locale, $blocks, $baseUrl, $request)) : [], $confirm)
            : new EditorBlocks([], array_map(static fn (DocumentProblem $problem): array => ['id' => DocumentView::ID, 'message' => $problem->text()], $document->problems));
        $translation = $page->translation($locale);
        $title = $translation?->title() ?? new Message('Page {id}', ['id' => (string) (int) $page->id()]);
        $errorCount = count($form->errors()) + count($editor->errors);
        $action = PageAdmin::editPath((int) $page->id()) . ($locale === $this->site->defaultLocale ? '' : '?locale=' . rawurlencode($locale));

        return $this->screens->render($request, '@page_admin/editor.html.twig', [
            'page' => $page,
            'page_title' => $title,
            'locale' => $locale,
            'locales' => $this->site->isMultilingual() ? $this->site->locales : [],
            'state' => PageAdmin::stateLabel($page->state()),
            'editable' => $editable,
            'form' => $form,
            'blocks' => $editor->list,
            'block_errors' => $editor->errors,
            'error_count' => $errorCount,
            'focus' => $errorCount > 0 ? null : $focus,
            'workflow_action' => PageAdmin::workflowPath((int) $page->id()),
            'transitions' => array_map(static fn (PageTransition $transition): array => ['value' => $transition->value, 'label' => Message::of($transition->label()), 'backwards' => $transition->isBackwards(), 'danger' => $transition === PageTransition::Trash], $this->workflow->available($page, $actor)),
            'url' => $translation === null ? null : $this->addresses->url($translation),
            'search' => $this->searchPreview($form, $page, $locale, $baseUrl),
            'details' => $editable ? $this->details->choices(Viewer::fromRequest($request, new Viewer($this->site->defaultLocale, $this->site->defaultTimezone))->locale, new PlaceholderPage($translation?->title() ?? '', $translation?->updatedAt())) : [],
            'description_length' => mb_strlen($form->text('description')),
            'description_max' => PublishChecker::DESCRIPTION_MAX,
            'report' => $refused ?? ($translation === null ? null : $this->checks->check($page, $translation->isDraft() ? $locale : null)),
            'translations' => $this->translations($page, $locale),
            'translations_action' => PageTranslationHandler::path((int) $page->id()),
            'draft_translation' => $translation?->isDraft() === true,
            'machine_drafted' => $translation?->isMachineDrafted() === true,
            'current_has_translation' => $translation !== null,
            'is_main_locale' => $locale === $this->site->defaultLocale,
            'may_publish' => $actor->has('page.publish'),
            'report_focus' => $refused !== null,
            'operations_action' => PageOperationsHandler::path((int) $page->id()),
            'schedule' => $actor->has(PageSchedule::PERMISSION) && !in_array($page->state(), [PageState::Archived, PageState::Trash], true) ? $this->schedule($request, $page) : null,
            'may_copy' => $actor->has('page.create') && $page->state() !== PageState::Trash,
            'place' => PageOperationsHandler::mayMove($actor) && $page->state() !== PageState::Trash ? $this->place($page, $actor, $request) : null,
            'revisions_url' => $translation === null ? null : PageRevisionsHandler::path((int) $page->id(), $locale, $this->site->defaultLocale),
            'delete_url' => $this->authorizer->can($actor, PageAction::Purge->value, $page) ? PagePurgeHandler::path((int) $page->id()) : null,
            'assistant' => $editable ? $this->assistant->panel($actor, PageAdmin::editPath((int) $page->id()) . ($locale === $this->site->defaultLocale ? '' : '?locale=' . rawurlencode($locale)), (int) $page->id(), $locale, self::SUGGESTED_FIELDS) : null,
            'assistant_screen' => 'page_editor',
            'document' => $document,
            'switch' => $switch,
            'edit_as' => $editable ? $this->editAs((int) $page->id(), $locale, $document?->editor->name ?? PageEditors::BLOCKS) : [],
            'action' => $document === null ? $action : PageDocumentHandler::path((int) $page->id(), $document->editor->name, $locale, $this->site->defaultLocale),
        ], $status);
    }

    /**
     * The *Edit as* group: the block view and every document editor that is on, the current one marked. Empty when
     * every document editor is off.
     *
     * @return list<array{name: string, label: string, current: bool}>
     */
    private function editAs(int $page, string $locale, string $current): array
    {
        $enabled = $this->editors->enabled();
        if ($enabled === []) {
            return [];
        }
        $items = [['name' => PageEditors::BLOCKS, 'label' => 'Blocks', 'current' => $current === PageEditors::BLOCKS]];
        foreach ($enabled as $editor) {
            $items[] = ['name' => $editor->name, 'label' => $editor->label, 'current' => $current === $editor->name];
        }

        return $items;
    }

    /**
     * The page's blocks as they would be shown on the site, for the document editors' preview, with nothing in it that
     * works as a form ({@see InertPreview}); null when the blocks can't be saved as they are (the errors say why).
     *
     * @param list<array<array-key, mixed>> $blocks
     */
    public function preview(string $locale, array $blocks, ServerRequestInterface $request): ?string
    {
        $uri = $request->getUri();
        try {
            $clean = $this->validator->validate($blocks);
        } catch (InvalidBlocks) {
            return null;
        }

        return InertPreview::of($this->renderer->html($clean->blocks, $this->contexts->create($locale, $uri->getScheme() . '://' . $uri->getAuthority(), $request)));
    }

    /**
     * The "Schedule" section: what is scheduled, and the form's values in the person's time zone (or what they typed,
     * when the schedule handler sent them back with a problem).
     *
     * @return array{action: string, timezone: string, published: bool, approved: bool, publish_at: ?\DateTimeImmutable, unpublish_at: ?\DateTimeImmutable, publish_value: string, unpublish_value: string}
     */
    private function schedule(ServerRequestInterface $request, Page $page): array
    {
        $timezone = PageScheduleHandler::timezone($request, $this->site);
        $typed = $request->getQueryParams();

        return [
            'action' => PageScheduleHandler::path((int) $page->id()),
            'timezone' => $timezone,
            'published' => $page->state() === PageState::Published,
            'approved' => $page->state() === PageState::Approved,
            'publish_at' => $page->publishAt(),
            'unpublish_at' => $page->unpublishAt(),
            'publish_value' => is_string($typed['publish_at'] ?? null) ? mb_substr($typed['publish_at'], 0, 32) : LocalTime::field($page->publishAt(), $timezone),
            'unpublish_value' => is_string($typed['unpublish_at'] ?? null) ? mb_substr($typed['unpublish_at'], 0, 32) : LocalTime::field($page->unpublishAt(), $timezone),
        ];
    }

    /**
     * Where the page is in the site, for the "Place in the site" section: the pages above it, the one-step moves it
     * can make, and the places it can be moved to. These don't grow with the site (H-2.9): the top level and the
     * pages at the top level, or up to {@see PageRows::CHOICES} pages found by their title (`?move_q=`); never
     * itself, the pages under it or pages in the trash.
     *
     * @return array{above: list<string>, shifts: list<array{value: string, label: string}>, parents: array<int|string, Message>, text: string, hint: Message}
     */
    private function place(Page $page, Actor $actor, ServerRequestInterface $request): array
    {
        $count = $this->pages->countChildren($page->parent());
        $shifts = array_filter([
            PageShift::Up->value => $page->position() > 0,
            PageShift::Down->value => $page->position() < $count - 1,
            PageShift::In->value => $page->position() > 0,
            PageShift::Out->value => $page->parent() !== null,
        ]);
        $parents = [PageOperationsHandler::TOP => new Message('The top level of the site')];
        $default = $this->site->defaultLocale;
        $known = $this->rows->rows(PageRow::above($page->treePath(), (int) $page->id()));
        $above = array_values(array_map(static fn (PageRow $up): string => $up->title($default) ?? sprintf('Page %d', $up->id), array_filter(array_map(static fn (int $id): ?PageRow => $known[$id] ?? null, PageRow::above($page->treePath(), (int) $page->id())))));
        $query = $request->getQueryParams();
        $text = mb_substr(trim(is_string($query['move_q'] ?? null) ? $query['move_q'] : ''), 0, 200);
        $found = $this->rows->parentChoices($actor, $text, $page);
        foreach ($found as $candidate) {
            $locale = $candidate->shownLocale($default);
            $parents[(string) $candidate->id] = new Message('Under “{title}” ({url})', [
                'title' => $candidate->title($default) ?? sprintf('Page %d', $candidate->id),
                'url' => $locale === null ? '' : $this->addresses->urlOf($candidate->id, $locale, $candidate->translations[$locale]['path']),
            ]);
        }

        return [
            'above' => $above,
            'shifts' => array_values(array_map(static fn (string $shift): array => ['value' => $shift, 'label' => PageShift::from($shift)->label()], array_keys($shifts))),
            'parents' => $parents,
            'text' => $text,
            'hint' => match (true) {
                $text === '' => new Message('The page goes to the end of the pages there. Only the pages at the top level are listed here: to move it under another page, find that page first.'),
                $found === [] => new Message('No page has “{text}” in its title. Search again, or choose one of these.', ['text' => $text]),
                default => new Message('The pages with “{text}” in their title, up to {max}. The page goes to the end of the pages there.', ['text' => $text, 'max' => (string) PageRows::CHOICES]),
            },
        ];
    }

    /**
     * Each of the site's languages (the main one first) with how far the page is in it: not written yet, a draft
     * (of its own, or because the page isn't published) or published; and the languages it can be copied from.
     * Empty when the site has one language.
     *
     * @return list<array{code: string, name: LanguageName, status: string, current: bool, url: string, sources: array<string, LanguageName>}>
     */
    private function translations(Page $page, string $current): array
    {
        if (!$this->site->isMultilingual()) {
            return [];
        }
        $locales = array_values(array_unique([$this->site->defaultLocale, ...$this->site->locales]));
        $sources = [];
        foreach ($locales as $locale) {
            if ($page->translation($locale) !== null) {
                $sources[$locale] = new LanguageName($locale);
            }
        }
        $rows = [];
        foreach ($locales as $locale) {
            $translation = $page->translation($locale);
            $rows[] = [
                'code' => $locale,
                'name' => new LanguageName($locale),
                'status' => match (true) {
                    $translation === null => 'Not written yet',
                    $translation->isMachineDrafted() => 'Drafted by the AI assistant, not checked yet',
                    $translation->isPublished() => 'Published',
                    $translation->isDraft() => 'Draft translation',
                    default => 'Draft',
                },
                'current' => $locale === $current,
                'url' => PageAdmin::editPath((int) $page->id()) . ($locale === $this->site->defaultLocale ? '' : '?locale=' . rawurlencode($locale)),
                'sources' => $translation === null ? $sources : [],
            ];
        }

        return $rows;
    }

    /**
     * What a search result could look like, from the form as it is now: the title, the address and the
     * description (or the summary when there is none).
     *
     * @return array{title: string, url: string, description: ?string}
     */
    private function searchPreview(Form $form, Page $page, string $locale, string $baseUrl): array
    {
        $translation = $page->translation($locale);
        $about = new PlaceholderPage($form->text('title'), $translation?->updatedAt());
        $title = $form->text('seo_title') !== '' ? $this->details->fill($form->text('seo_title'), $locale, $about) : $form->text('title');
        $description = $form->text('description') !== '' ? $this->details->fill($form->text('description'), $locale, $about) : $form->text('summary');

        return [
            'title' => $title === '' ? 'Untitled page' : $title . ' - ' . $this->site->name,
            'url' => $baseUrl . ($translation === null ? '/' : $this->addresses->url($translation)),
            'description' => $description === '' ? null : $description,
        ];
    }

    /**
     * The HTML of every block with rich text (also inside columns), cleaned as it would be saved, keyed by the
     * block's pointer. A block that can't be saved yet gets no preview.
     *
     * @param list<mixed> $blocks
     *
     * @return array<string, string>
     */
    private function previews(array $blocks, BlockContext $context, string $pointer = '/blocks'): array
    {
        $previews = [];
        foreach ($blocks as $index => $block) {
            $at = $pointer . '/' . $index;
            $type = is_array($block) && is_string($block['type'] ?? null) ? $this->types->get($block['type']) : null;
            if ($type === null || !is_array($block)) {
                continue;
            }
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $previews += $this->inside($type->schema(), $data, $at . '/data', $context);
            $hasHtml = array_any(BlockData::properties($type->schema()), static fn (array $property): bool => ControlKind::of($property) === ControlKind::Html);
            if ($hasHtml) {
                try {
                    $clean = $this->validator->validate([$block]);
                    $previews[$at] = InertPreview::of($this->renderer->html($clean->blocks, $context));
                } catch (InvalidBlocks) {
                    // Nothing to show until it can be saved.
                }
            }
        }

        return $previews;
    }

    /**
     * One context for every preview of the page, with what they need from the media library looked up at once.
     *
     * @param list<mixed> $blocks
     */
    private function previewContext(string $locale, array $blocks, string $baseUrl, ServerRequestInterface $request): BlockContext
    {
        $context = $this->contexts->create($locale, $baseUrl, $request);
        try {
            $this->renderer->preload($this->validator->validate($blocks)->blocks, $context);
        } catch (InvalidBlocks) {
            // Blocks that can't be saved yet are previewed one by one.
        }

        return $context;
    }

    /**
     * The previews of the blocks inside a block's data: in its block lists, also inside its items (columns).
     *
     * @param array<string, mixed>    $schema
     * @param array<array-key, mixed> $data
     *
     * @return array<string, string>
     */
    private function inside(array $schema, array $data, string $pointer, BlockContext $context): array
    {
        $previews = [];
        foreach (BlockData::properties($schema) as $name => $property) {
            $value = $data[$name] ?? null;
            $kind = ControlKind::of($property);
            if (!is_array($value) || !in_array($kind, [ControlKind::Blocks, ControlKind::Items], true)) {
                continue;
            }
            if ($kind === ControlKind::Blocks) {
                $previews += $this->previews(array_values($value), $context, $pointer . '/' . $name);
                continue;
            }
            /** @var array<string, mixed> $items */
            $items = is_array($property['items'] ?? null) ? $property['items'] : [];
            foreach (array_values($value) as $index => $item) {
                $previews += $this->inside($items, is_array($item) ? $item : [], sprintf('%s/%s/%d', $pointer, $name, $index), $context);
            }
        }

        return $previews;
    }

    /**
     * @param array<int, string|Message> $choices
     *
     * @return array<string, string|Message>
     */
    private static function prefixed(array $choices): array
    {
        $prefixed = [];
        foreach ($choices as $id => $label) {
            $prefixed[self::MEDIA_PREFIX . $id] = $label;
        }

        return $prefixed;
    }

    /**
     * The media id of a share image choice (`media-12`), or null.
     */
    public static function mediaId(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^' . self::MEDIA_PREFIX . '([1-9]\\d*)$/', $value, $id) === 1 ? (int) $id[1] : null;
    }

    /**
     * @param positive-int $max
     */
    private static function length(int $max): Length
    {
        return new Length(max: $max, maxMessage: '{field} must be {{ limit }} characters or fewer');
    }
}
