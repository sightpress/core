<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Site;

use DI\Container;
use Psr\Clock\ClockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\Contract\VerificationCodes;
use SightPress\Core\Auth\Provisioning\DemoAccounts;
use SightPress\Core\Block\Type\AccordionBlock;
use SightPress\Core\Block\Type\AudioBlock;
use SightPress\Core\Block\Social\SocialIcons;
use SightPress\Core\Block\Social\SocialLinks;
use SightPress\Core\Block\Type\ButtonGroupBlock;
use SightPress\Core\Block\Type\CalloutBlock;
use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Type\CodeBlock;
use SightPress\Core\Block\Type\ContactDetailsBlock;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Core\Block\Type\SocialLinksBlock;
use SightPress\Core\Content\BlockIconCatalogue;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\AssetUrls;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Theme\ThemeBlockColours;
use SightPress\Core\Theme\ThemeLoader;
use SightPress\Core\Block\Type\DividerBlock;
use SightPress\Core\Block\Type\EmbedBlock;
use SightPress\Core\Block\Type\FaqBlock;
use SightPress\Core\Block\Type\ListBlock;
use SightPress\Core\Block\Type\QuoteBlock;
use SightPress\Core\Block\Type\SpacerBlock;
use SightPress\Core\Block\Type\TableBlock;
use SightPress\Core\Template\Translations;
use Symfony\Component\Translation\Translator;
use SightPress\Core\Block\Type\SignLanguageVideoBlock;
use SightPress\Core\Block\Type\FileDownloadBlock;
use SightPress\Core\Block\Type\GalleryBlock;
use SightPress\Core\Block\Type\VideoBlock;
use SightPress\Core\Contact\ContactFormBlock;
use SightPress\Core\Media\Admin\Provisioning\DemoMedia;
use SightPress\Core\Media\MediaEditor;
use SightPress\Core\Media\MediaException;
use SightPress\Core\Media\MediaUploader;
use SightPress\Core\Menu\Contract\MenuName;
use SightPress\Core\Menu\MenuEditor;
use SightPress\Core\Menu\MenuNode;
use SightPress\Core\Menu\Provisioning\DemoMenu;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRedirects;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Page\Provisioning\DemoPages;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\Contract\RoleGrants;
use SightPress\Core\Rbac\RoleGrantPolicy;
use SightPress\Core\Site\Contract\FirstAdmin;
use SightPress\Core\Site\Contract\SiteProvisioning;
use SightPress\Core\Page\PageAddresses;
use SightPress\Core\Page\PageListBlock;
use SightPress\Core\Page\PageListQuery;
use SightPress\Core\Tests\Support\AuthFixture;
use SightPress\Core\Tests\Support\MediaFixture;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Core\Tests\Support\RecordingEvents;
use SightPress\Core\User\AccountRegistrar;
use SightPress\Core\User\Contract\PendingAccounts;

#[CoversClass(DemoMedia::class)]
#[CoversClass(DemoAccounts::class)]
#[CoversClass(DemoPages::class)]
#[CoversClass(DemoMenu::class)]
#[CoversClass(SiteProvisioning::class)]
#[UsesNamespace('SightPress\Core')]
final class DemoContentTest extends TestCase
{
    private AuthFixture $auth;

    private MediaFixture $media;

    private PageFixture $pages;

    private MenuEditor $menus;

    protected function setUp(): void
    {
        $this->auth = new AuthFixture();
        $this->media = new MediaFixture(database: $this->auth->database);
        $this->pages = new PageFixture($this->auth->database, [
            new GalleryBlock(), new VideoBlock(), new AudioBlock(), new FileDownloadBlock(), new ContactFormBlock($this->auth->templates),
            new ButtonGroupBlock(), new ContactDetailsBlock(PageFixture::site(['en-GB', 'pt-PT']), $this->auth->database->settings(), new Translations(new Translator('en-GB'))), self::socialLinks($this->auth->database->settings()),
            new CodeBlock(new CodeLanguageCatalogue(CodeLanguages::all()), new Translations(new Translator('en-GB')), new AssetUrls()),
            new QuoteBlock(), new ListBlock(new Translations(new Translator('en-GB'))), new CalloutBlock(new Translations(new Translator('en-GB'))), new AccordionBlock(), new FaqBlock(), new DividerBlock(), new SpacerBlock(), new TableBlock(new Translations(new Translator('en-GB'))),
            new EmbedBlock($this->auth->templates), new SignLanguageVideoBlock(),
            new PageListBlock(new PageListQuery($this->auth->database->entityManager, new PageAddresses(PageFixture::site(['en-GB', 'pt-PT']), new PageRepository($this->auth->database->entityManager), $this->auth->database->settings()), $this->auth->database->settings())),
        ]);
        $this->menus = new MenuEditor($this->auth->database->entityManager, new RecordingEvents());
    }

    private static function socialLinks(SiteSettings $settings): SocialLinksBlock
    {
        $icons = new BlockIconCatalogue(SocialIcons::all());

        return new SocialLinksBlock(new SocialLinks($settings, $icons), $icons, new ThemeBlockColours(new ThemeLoader()->load(TemplatePaths::defaultTheme())));
    }

    protected function tearDown(): void
    {
        $this->media->remove();
    }

    public function testNothingHappensWithoutTheDemoFlag(): void
    {
        $event = $this->event(false);
        foreach ([new DemoMedia(), new DemoAccounts(), new DemoPages(), new DemoMenu()] as $step) {
            $step($event);
        }

        self::assertSame([], $event->lines());
        self::assertSame([], $this->media->repository()->newest(10));
    }

    public function testAddsMediaAccountsAPageWithEveryBlockAndMenuEntries(): void
    {
        $event = $this->event(true);
        $event->setAdminId((int) $this->auth->user('ada@example.org', 'admin')->id());
        foreach ([new DemoMedia(), new DemoAccounts(), new DemoPages(), new DemoMenu()] as $step) {
            $step($event);
        }

        $files = $this->media->repository()->newest(10);
        self::assertCount(5, $files);
        foreach ($files as $file) {
            self::assertTrue($file->isPublished(), $file->originalName());
        }
        $picture = $this->media->repository()->find((int) $event->shared('demo.picture'));
        self::assertSame('A test pattern: coloured bars, a gradient and circles.', $picture?->altText('en-GB'));
        self::assertNotNull($this->media->repository()->find((int) $event->shared('demo.audio'))?->transcript('en-GB'));

        foreach (['bea@example.org' => 'editor', 'cleo@example.org' => 'contributor', 'max@example.org' => 'member'] as $email => $role) {
            $user = $this->auth->users->findByEmail($email);
            self::assertNotNull($user);
            self::assertTrue($user->isPending());
            self::assertSame([$role], array_map(static fn ($r) => $r->name(), $this->auth->database->roles()->rolesOf((int) $user->id())));
        }
        self::assertMatchesRegularExpression('/^Demo editor Bea: Give the setup code \d{3} \d{3} to bea@example.org\./', $event->lines()[1]);

        $page = $this->pages->repository()->find((int) $event->shared('demo.page'));
        self::assertNotNull($page);
        self::assertSame(PageState::Published, $page->state());
        $types = array_values(array_unique(array_map(static fn (array $block): string => $block['type'], $page->translation('en-GB')?->blocks() ?? [])));
        self::assertSame(['heading', 'rich_text', 'image', 'call_to_action', 'button_group', 'hero', 'contact_details', 'social_links', 'quote', 'list', 'callout', 'accordion', 'divider', 'faq', 'spacer', 'code', 'table', 'columns', 'gallery', 'video', 'audio', 'file_download', 'contact_form', 'page_list', 'embed', 'sign_language_video'], $types);
        $subpage = $this->pages->repository()->find((int) $event->shared('demo.subpage'));
        self::assertSame(['every-block/under', $event->shared('demo.contributor')], [$subpage?->translation('en-GB')?->path(), $subpage?->authorId()]);

        $members = $this->pages->repository()->find((int) $event->shared('demo.members'));
        self::assertSame([PageState::Published, false, 'for-members'], [$members?->state(), $members?->isPublic(), $members?->translation('en-GB')?->path()]);
        $old = $this->pages->repository()->findByPath('en-GB', 'old-news');
        self::assertSame(PageState::Trash, $old?->page()->state());
        foreach ([$page, $subpage, $members] as $translated) {
            self::assertTrue($translated?->translation('pt-PT')?->isPublished(), 'copied into pt-PT and published there');
        }
        self::assertSame('every-block/under', $subpage?->translation('pt-PT')?->path());
        self::assertSame('every-block', $this->pages->redirects()->find('en-GB', 'visit')?->target());
        foreach (['landing', 'sidebar', 'full-width'] as $layout) {
            $inLayout = $this->pages->repository()->findByPath('en-GB', $layout . '-page')?->page();
            self::assertSame([$layout, PageState::Published], [$inLayout?->layout(), $inLayout?->state()]);
            self::assertTrue($inLayout?->translation('pt-PT')?->isPublished(), 'copied into pt-PT and published there');
        }

        $main = $this->menus->tree(MenuName::Main);
        self::assertSame([$page->id(), $members?->id()], array_map(static fn (MenuNode $node) => $node->item->pageId(), $main));
        self::assertSame([$subpage->id()], array_map(static fn (MenuNode $node) => $node->item->pageId(), $main[0]->children));
        $settings = $this->auth->database->settings();
        self::assertSame(DemoPages::PROFILES, SiteProfile::read($settings)->sameAs);
        $social = self::socialLinks($settings)->render(['colour' => 'brand', 'text' => 'visible'], new PlainBlockContext());
        foreach (['Facebook', 'Instagram', 'LinkedIn', 'YouTube', 'Bluesky'] as $network) {
            self::assertStringContainsString('>' . $network . '<', $social, 'the links to social networks show the example profiles');
        }
        self::assertStringNotContainsString('mastodon', strtolower($social));
        self::assertSame([
            'Added example profiles on other sites, for the links to social networks.',
            'Added the demo page "Every kind of block" (/every-block) and a page under it.',
            'Added a page for members only (/for-members), a page in the trash (/old-news) and a redirect from /visit to /every-block.',
            'Added a page in each of the landing, sidebar and full-width layouts.',
            'Copied the demo pages into pt-PT and published them there, to translate.',
        ], array_slice($event->lines(), 4));
    }

    public function testTheProfilesTheSiteAlreadyListsAreKept(): void
    {
        $settings = $this->auth->database->settings();
        $settings->set(SiteProfile::SAME_AS, 'https://www.example.org/ours');
        $event = $this->event(true);
        $event->setAdminId((int) $this->auth->user('ada@example.org', 'admin')->id());
        foreach ([new DemoMedia(), new DemoAccounts(), new DemoPages()] as $step) {
            $step($event);
        }

        self::assertSame(['https://www.example.org/ours'], SiteProfile::read($settings)->sameAs);
        self::assertNotContains('Added example profiles on other sites, for the links to social networks.', $event->lines());
    }

    public function testPagesNeedTheirMediaAndAMissingFileIsSaid(): void
    {
        $event = $this->event(true);
        try {
            new DemoPages()($event);
            self::fail('The pages need the media first.');
        } catch (\LogicException $exception) {
            self::assertSame('The demo picture is missing.', $exception->getMessage());
        }
        new DemoMenu()($event);
        self::assertSame([], $this->menus->tree(MenuName::Main), 'no page, no menu entry');

        $this->expectException(MediaException::class);
        $this->expectExceptionMessage('The demo file harbour.jpg could not be copied.');
        new DemoMedia($this->media->directory->path . '/nowhere')($event);
    }

    private function event(bool $demo): SiteProvisioning
    {
        $auth = $this->auth;

        return new SiteProvisioning($this->pages->site, new Container([
            MediaUploader::class => $this->media->uploader(),
            MediaEditor::class => new MediaEditor($this->media->repository(), $this->media->files(), $this->media->clock, new RecordingEvents()),
            PendingAccounts::class => new AccountRegistrar($auth->users, $auth->avatars(), $auth->clock),
            RoleGrants::class => new RoleGrantPolicy($auth->database->roles(), new RecordingEvents()),
            VerificationCodes::class => $auth->codes(),
            PageEditor::class => $this->pages->editor(),
            PageRepository::class => $this->pages->repository(),
            PageRedirects::class => $this->pages->redirects(),
            ClockInterface::class => $this->pages->clock,
            MenuEditor::class => $this->menus,
            SiteSettings::class => $this->auth->database->settings(),
        ]), new FirstAdmin('ada@example.org', 'Ada', 'Lovelace'), 'https://demo.example', $demo);
    }
}
