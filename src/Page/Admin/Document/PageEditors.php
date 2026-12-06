<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document;

use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Page\Admin\Document\Html\HtmlCodec;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownCodec;
use SightPress\Core\Page\Admin\Document\Text\TextCodec;
use SightPress\Core\Template\Translations;
use SightPress\Module\Setting\Setting;
use SightPress\Module\Setting\SettingType;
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

    /** The settings that turn the HTML and Markdown editors on and off. */
    public const string HTML = 'page.editor_html';

    public const string MARKDOWN = 'page.editor_markdown';

    public const string TEXT = 'page.editor_text';

    /**
     * @param list<DocumentEditor> $editors
     */
    public function __construct(private SiteSettings $settings, private array $editors = [])
    {
    }

    /**
     * Core's document editors, in the order of the *Edit as* group.
     *
     * @return list<DocumentEditor>
     */
    public static function core(BlockTypeCatalogue $types, ?Translations $translations = null): array
    {
        return [
            new DocumentEditor('html', 'HTML', self::HTML, new HtmlCodec($types), 'Each block is an <sp-block> element. Keep a block’s ref to keep the block, and leave it out for a new one. Text blocks are HTML, a heading block is one <h2> to <h6>, a table block is a <table> with its <caption>, other blocks have one <sp-field> for each field, and blocks inside a block are in <sp-place> elements. HTML outside the blocks becomes new blocks. What isn’t allowed in text is taken out when you save, and listed first. Tab leaves the text box.'),
            new DocumentEditor('markdown', 'Markdown', self::MARKDOWN, new MarkdownCodec($types), 'Each block is between a start marker such as “::: block image b4” and an end marker “:::”. Keep a block’s number to keep the block, and leave it out for a new one. Text is Markdown, a heading block is one line such as “## Opening hours”, a table block is its caption and a pipe table, and other blocks are “name: value” lines. Text outside the markers becomes new blocks. Tab leaves the text box.'),
            new DocumentEditor('text', 'Text only (no formatting)', self::TEXT, new TextCodec($types, $translations), 'Each block starts with a line such as “[Block 4: Picture]” and ends with “[End of block 4]”. Keep a block’s number to keep the block; a new block starts with “[New block: Text]” and ends with “[End of new block]”. Fields are “Label: value” lines, a table is its Columns: and Row: lines with the cells split by |, and text is paragraphs, “- ” lists and links written as their words followed by the address in angle brackets, such as “Contact us <https://example.org/contact>”. Text outside the markers becomes text blocks. Tab leaves the text box.', 'The text-only editor doesn’t support text formats such as bold, colours or the language of a phrase. Any text block or table you change here loses its formatting. To keep it, use Blocks, HTML or Markdown.'),
        ];
    }

    /**
     * The settings that turn core's document editors on and off, all on by default.
     *
     * @return list<Setting>
     */
    public static function settings(): array
    {
        return [
            new Setting(self::HTML, 'Let people edit pages as HTML', SettingType::Boolean, true, help: 'People who may edit a page can also write it as HTML, with <sp-block> elements for its blocks. What isn’t allowed in text is taken out when the page is saved, and listed first. Pages are always kept as blocks, so turning this off changes no page.'),
            new Setting(self::MARKDOWN, 'Let people edit pages as Markdown', SettingType::Boolean, true, help: 'People who may edit a page can also write it as Markdown, with a short notation for blocks that aren’t text. Pages are always kept as blocks, so turning this off changes no page.'),
            new Setting(self::TEXT, 'Let people edit pages as text only', SettingType::Boolean, true, help: 'A convenience editor for quick plain writing. It doesn’t support text formats such as bold, colours or the language of a phrase: a text block or table changed in it loses its formatting, and people are warned before they write and again before they save. Pages are always kept as blocks, so turning this off changes no page.'),
        ];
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
