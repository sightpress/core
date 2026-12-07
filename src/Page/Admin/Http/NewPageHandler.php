<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Http;

use SightPress\Core\Template\Message;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Admin\PageRow;
use SightPress\Core\Page\Admin\PageRows;
use SightPress\Core\Page\PageAddresses;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageException;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Tenant\Site;
use Slim\Exception\HttpForbiddenException;
use Symfony\Component\Validator\Constraints\Length;

/**
 * `/admin/pages/new`: starts a page as a draft, with its title, the page it goes under and its layout, then opens
 * it in the editor. Needs `page.create`.
 *
 * The places offered don't grow with the site (H-2.9): the top level, the pages at the top level, and up to
 * {@see PageRows::CHOICES} pages found by their title with the search form above (`?parent_q=`); `?under=<id>` (the
 * page list's "Start a new page under …") offers and chooses that page.
 */
final readonly class NewPageHandler implements RequestHandlerInterface
{
    public const string PATH = PageAdmin::PATH . '/new';

    public const string TOP = 'top';

    public function __construct(
        private AdminScreens $screens,
        private FormValidator $validator,
        private PageRepository $pages,
        private PageEditor $editor,
        private PageAdmin $admin,
        private Site $site,
        private PageRows $rows,
        private PageAddresses $addresses,
    ) {
    }

    /**
     * The form, offering the places that `$text` finds (or the top-level pages) and the page `$chosen`, chosen.
     */
    public function form(Actor $actor, string $text = '', ?int $chosen = null): Form
    {
        $parents = [self::TOP => 'None: a top-level page'];
        $found = $this->rows->parentChoices($actor, $text);
        $picked = $chosen === null ? null : $this->rows->parentChoice($actor, $chosen);
        foreach ($picked === null ? $found : [$picked, ...$found] as $row) {
            $parents['page-' . $row->id] = $this->placeName($row);
        }
        $hint = match (true) {
            $text === '' => new Message('The page this one belongs to. Its address starts with that page’s address. Only the pages at the top level are listed here: to put it under another page, find that page first.'),
            $found === [] => new Message('No page has “{text}” in its title. Search again, or choose one of these.', ['text' => $text]),
            default => new Message('The pages with “{text}” in their title, up to {max}. The page this one belongs to: its address starts with that page’s address.', ['text' => $text, 'max' => (string) PageRows::CHOICES]),
        };

        return Form::create(
            'new-page',
            new Field('title', 'Title', hint: 'You can change it later.', constraints: [new Length(max: PageContent::TITLE_MAX_LENGTH, maxMessage: 'The title must be {{ limit }} characters or fewer')]),
            new Field('parent', 'Put it under', FieldType::Select, hint: $hint, choices: $parents),
            new Field('layout', 'Layout', FieldType::Radios, choices: $this->admin->layouts()),
        )->withValues(['parent' => $picked === null ? self::TOP : 'page-' . $picked->id, 'layout' => 'default']);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!$actor->has('page.create')) {
            throw new HttpForbiddenException($request);
        }
        $query = $request->getQueryParams();
        $text = mb_substr(trim(is_string($query['parent_q'] ?? null) ? $query['parent_q'] : ''), 0, 200);
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $posted = $request->getMethod() === 'POST';
        $form = $posted
            ? $this->form($actor, '', self::chosen(is_string($body['parent'] ?? null) ? substr($body['parent'], 5) : null))
            : $this->form($actor, $text, self::chosen($query['under'] ?? null));
        if ($posted) {
            $form = $this->validator->submit($form, $body);
            if ($form->isValid()) {
                $parentValue = $form->text('parent');
                $parent = $parentValue === self::TOP ? null : $this->pages->find((int) substr($parentValue, 5));
                try {
                    $page = $this->editor->create($this->site->defaultLocale, new PageContent($form->text('title')), $parent, $actor->userId);
                    if ($form->text('layout') !== $page->layout()) {
                        $page->setLayout($form->text('layout'), $page->createdAt());
                        $this->pages->flush();
                    }

                    return $this->screens->redirect($request, PageAdmin::editPath((int) $page->id()), new Message('“{title}” has been started as a draft. Add its content, then save it.', ['title' => $form->text('title')]));
                } catch (PageException $exception) {
                    $form = $form->withErrors(['title' => $exception->text()]);
                }
            }
        }

        return $this->screens->render($request, '@page_admin/new.html.twig', [
            'form' => $form,
            'action' => self::PATH,
            'parent_q' => $text,
        ], $form->submitted && !$form->isValid() ? 422 : 200);
    }

    /**
     * A page id from the query or the form, or null.
     */
    private static function chosen(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) && $value !== '0' ? (int) $value : null;
    }

    /**
     * A place's title and address, so pages with the same title can be told apart.
     */
    private function placeName(PageRow $row): string
    {
        $locale = $row->shownLocale($this->site->defaultLocale);
        $title = $row->title($this->site->defaultLocale) ?? sprintf('Page %d', $row->id);

        return $locale === null ? $title : sprintf('%s (%s)', $title, $this->addresses->urlOf($row->id, $locale, $row->translations[$locale]['path']));
    }
}
