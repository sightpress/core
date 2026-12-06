<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Page\Admin\Document\DocumentEditor;
use SightPress\Core\Page\Admin\Document\Markdown\MarkdownCodec;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Tests\Support\ArraySiteSettings;
use SightPress\Module\Setting\Setting;

#[CoversClass(PageEditors::class)]
#[CoversClass(DocumentEditor::class)]
#[UsesNamespace('SightPress\Core')]
final class PageEditorsTest extends TestCase
{
    public function testCoreHasTheMarkdownEditorOnByDefault(): void
    {
        $settings = new ArraySiteSettings();
        $editors = new PageEditors($settings, PageEditors::core(new BlockTypeCatalogue()));

        self::assertSame([['markdown', 'Markdown', PageEditors::MARKDOWN]], array_map(static fn (DocumentEditor $editor): array => [$editor->name, $editor->label, $editor->setting], $editors->enabled()));
        self::assertInstanceOf(MarkdownCodec::class, $editors->get('markdown')?->codec);
        self::assertNull($editors->named('markdown')->notice ?? null);
        self::assertSame([[PageEditors::MARKDOWN, true]], array_map(static fn (Setting $setting): array => [$setting->key, $setting->default], PageEditors::settings()));

        $settings->set(PageEditors::MARKDOWN, '0');
        self::assertSame([], $editors->enabled());
        self::assertNull($editors->get('markdown'));
        self::assertTrue($editors->exists('markdown'));
        self::assertSame('Markdown', $editors->named('markdown')?->label);
        self::assertFalse($editors->exists('nothing'));
    }

    public function testRemembersTheEditorUsedLastWhileItIsOn(): void
    {
        $settings = new ArraySiteSettings();
        $editors = new PageEditors($settings, PageEditors::core(new BlockTypeCatalogue()));
        $session = new Session();

        self::assertNull($editors->remembered($session));
        $editors->remember($session, 'markdown');
        self::assertSame('markdown', $editors->remembered($session)?->name);
        $settings->set(PageEditors::MARKDOWN, '0');
        self::assertNull($editors->remembered($session), 'turned off: the block view');
        $editors->remember($session, PageEditors::BLOCKS);
        self::assertNull($editors->remembered($session));
    }
}
