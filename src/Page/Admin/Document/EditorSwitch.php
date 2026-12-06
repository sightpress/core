<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Page\Admin\Http\PageDocumentHandler;
use SightPress\Core\Page\Admin\PageAdmin;

/**
 * Going from one page editor to another with *Edit as* (page-editors.md, *Switching editors*): the editor to go to and
 * its address. The buttons send the form, so a form with changes that aren't saved asks first: save, then switch, or
 * switch without saving.
 */
final readonly class EditorSwitch
{
    /** The `op` of an *Edit as* button is this followed by the editor's name. */
    public const string OP = 'switch:';

    /** The field of "Save, then edit as …": the editor to open after saving. */
    public const string THEN = 'then';

    /** `id` of the question asked when there are changes. */
    public const string ID = 'editor-switch';

    public function __construct(
        public string $name,
        public string $label,
        public string $url,
    ) {
    }

    /**
     * The switch to an editor that is on (or the block view), null when there is no such editor or it is off.
     */
    public static function to(PageEditors $editors, string $name, int $page, string $locale, string $defaultLocale): ?self
    {
        if ($name === PageEditors::BLOCKS) {
            $query = ['editor' => PageEditors::BLOCKS] + ($locale === $defaultLocale ? [] : ['locale' => $locale]);

            return new self(PageEditors::BLOCKS, 'Blocks', PageAdmin::editPath($page) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        }
        $editor = $editors->get($name);

        return $editor === null ? null : new self($editor->name, $editor->label, PageDocumentHandler::path($page, $editor->name, $locale, $defaultLocale));
    }

    /**
     * Where to go after saving: the editor "Save, then edit as …" asked for, or null to stay.
     *
     * @param array<array-key, mixed> $body
     */
    public static function after(PageEditors $editors, array $body, int $page, string $locale, string $defaultLocale): ?string
    {
        $then = $body[self::THEN] ?? null;

        return is_string($then) ? self::to($editors, $then, $page, $locale, $defaultLocale)?->url : null;
    }
}
