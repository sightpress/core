<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Http\Session\Session;
use SightPress\Core\Site\Contract\SiteSettings;

/**
 * The document editors a site has, which of them are on (each has a setting, on by default), and the editor a person
 * used last, which the page editor opens next time while it is still on. The block view is always there.
 */
final readonly class PageEditors
{
    /** The block view's name in the *Edit as* group and in the session. */
    public const string BLOCKS = 'blocks';

    /** Where the editor last used is kept for the person. */
    public const string SESSION = 'page_admin.editor';

    /**
     * @param list<DocumentEditor> $editors
     */
    public function __construct(private SiteSettings $settings, private array $editors = [])
    {
    }

    /**
     * The editors that are on, in the order of the *Edit as* group.
     *
     * @return list<DocumentEditor>
     */
    public function enabled(): array
    {
        return array_values(array_filter($this->editors, fn (DocumentEditor $editor): bool => ($this->settings->get($editor->setting) ?? '1') === '1'));
    }

    /**
     * The editor with the name, while it is on.
     */
    public function get(string $name): ?DocumentEditor
    {
        return array_find($this->enabled(), static fn (DocumentEditor $editor): bool => $editor->name === $name);
    }

    /**
     * Whether the site has an editor with the name, on or off.
     */
    public function exists(string $name): bool
    {
        return $this->named($name) !== null;
    }

    /**
     * The editor with the name, on or off (to show a text written in it after it was turned off).
     */
    public function named(string $name): ?DocumentEditor
    {
        return array_find($this->editors, static fn (DocumentEditor $editor): bool => $editor->name === $name);
    }

    /**
     * The document editor the person used last, while it is on; null for the block view.
     */
    public function remembered(Session $session): ?DocumentEditor
    {
        $name = $session->get(self::SESSION);

        return is_string($name) ? $this->get($name) : null;
    }

    public function remember(Session $session, string $name): void
    {
        $session->set(self::SESSION, $name);
    }
}
