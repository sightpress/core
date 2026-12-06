<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use Psr\Clock\ClockInterface;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageException;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Template\Message;

/**
 * Saves the page editor's form with the page's blocks, whichever editor made them (the block view or a document
 * editor): the fields about the page are checked, then the blocks go through the block checks, and the page is
 * written as a new revision.
 */
final readonly class PageSaving
{
    public function __construct(
        private FormValidator $validator,
        private PageEditorScreen $screen,
        private PageEditor $editor,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed>                                                                        $body
     * @param list<array{type: string, version: int, data: array<array-key, mixed>, styles?: array<string, string>}> $blocks
     */
    public function save(Actor $actor, Page $page, string $locale, array $body, array $blocks): SaveOutcome
    {
        $form = $this->validator->submit($this->screen->form($locale, $page, PageEditorScreen::mediaId($body['social_image'] ?? null)), $body);
        if (!$form->isValid()) {
            return new SaveOutcome($form);
        }
        try {
            /** @var list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks */
            $content = new PageContent(
                $form->text('title'),
                $form->text('slug'),
                $form->text('summary'),
                $form->text('description'),
                $blocks,
                $form->has('social_image') ? PageEditorScreen::mediaId($form->text('social_image')) : null,
                $form->text('seo_title'),
                $form->text('noindex') === '1',
                $form->text('canonical_url'),
                // While search is off the checkbox isn't on the form, and the page keeps its choice.
                $form->has(PageEditorScreen::EXCLUDE_FROM_SEARCH) ? $form->text(PageEditorScreen::EXCLUDE_FROM_SEARCH) === '1' : ($page->translation($locale)?->isExcludedFromSiteSearch() ?? false),
            );
            if ($form->text('layout') !== $page->layout()) {
                $page->setLayout($form->text('layout'), $this->clock->now());
            }
            $public = $form->text('visibility') === PageEditorScreen::EVERYONE;
            if ($public !== $page->isPublic()) {
                $page->setPublic($public, $this->clock->now());
            }
            $this->editor->save($page, $locale, $content, $actor->userId);
        } catch (InvalidBlocks $exception) {
            $errors = [];
            foreach ($exception->violations as $violation) {
                $errors['/blocks' . $violation->pointer] ??= $violation->message;
            }

            return new SaveOutcome($form, $errors);
        } catch (PageException $exception) {
            // The form has checked the other fields already: what is left is about the address.
            return new SaveOutcome($form->withErrors(['slug' => $exception->text()]));
        }

        return new SaveOutcome($form, saved: new Message(
            $page->state() === PageState::Published ? 'Saved “{title}”. The changes are on the site now.' : 'Saved “{title}”.',
            ['title' => $content->title],
        ));
    }

    /**
     * Whether the fields about the page as sent differ from the saved ones.
     *
     * @param array<array-key, mixed> $body
     */
    public function fieldsChanged(Form $saved, array $body): bool
    {
        foreach ($saved->fields() as $field) {
            $value = $body[$field->name] ?? '';
            if ((is_string($value) ? str_replace("\r\n", "\n", $value) : '') !== $saved->text($field->name)) {
                return true;
            }
        }

        return false;
    }
}
