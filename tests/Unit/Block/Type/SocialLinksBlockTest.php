<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Rule\SocialColourRule;
use SightPress\Core\Block\Social\SocialIcons;
use SightPress\Core\Block\Social\SocialLinks;
use SightPress\Core\Block\Type\SocialLinksBlock;
use SightPress\Core\Content\BlockIconCatalogue;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Core\Theme\ThemeBlockColours;
use SightPress\Core\Theme\ThemeLoader;
use SightPress\Module\Block\BlockOption;

#[CoversClass(SocialLinksBlock::class)]
#[CoversClass(SocialLinks::class)]
#[CoversClass(SocialColourRule::class)]
#[UsesNamespace('SightPress\Core')]
final class SocialLinksBlockTest extends TestCase
{
    private CoreSiteDatabase $database;

    private SocialLinksBlock $type;

    protected function setUp(): void
    {
        $this->database = new CoreSiteDatabase();
        $icons = new BlockIconCatalogue(SocialIcons::all());
        $theme = new ThemeLoader()->load(TemplatePaths::defaultTheme());
        $this->type = new SocialLinksBlock(new SocialLinks($this->database->settings(), $icons), $icons, new ThemeBlockColours($theme));
        $this->links('https://www.facebook.com/library', 'https://social.example.org/@library', 'https://www.snapchat.com/add/library');
    }

    public function testDescribesItself(): void
    {
        self::assertSame(['social_links', 'Links to social networks', 1, null], [$this->type->name(), $this->type->label(), $this->type->version(), $this->type->structuredData([], new PlainBlockContext())]);
        self::assertSame(['a' => 1], $this->type->upgradeData(1, ['a' => 1]));
        self::assertSame(['colour', 'text'], $this->type->schema()['required']);
        self::assertSame(['align', 'background', 'spacing'], array_map(static fn (BlockOption $option): string => $option->value, $this->type->styles()->options));
    }

    public function testEveryLinkHasItsNameAndAHiddenIcon(): void
    {
        $html = $this->type->render(['colour' => 'monochrome', 'text' => 'visible'], new PlainBlockContext());

        self::assertStringStartsWith('<ul class="block-social-links" role="list"><li><a class="block-social-links__link" rel="me" href="https://www.facebook.com/library"><svg ', $html);
        self::assertSame(3, substr_count($html, 'aria-hidden="true"'));
        self::assertSame(3, substr_count($html, 'focusable="false"'));
        self::assertStringContainsString('<span>Facebook</span>', $html);
        self::assertStringContainsString('<span>social.example.org</span>', $html, 'an unknown site is named by its host');
        self::assertStringNotContainsString(' color="', $html);
        self::assertSame("- [Facebook](https://www.facebook.com/library)\n- [social.example.org](https://social.example.org/@library)\n- [Snapchat](https://www.snapchat.com/add/library)", $this->type->renderMarkdown([], new PlainBlockContext()));

        $icons = $this->type->render(['colour' => 'monochrome', 'text' => 'hidden'], new PlainBlockContext());
        self::assertStringContainsString('block-social-links--icons', $icons);
        self::assertSame(3, substr_count($icons, '<span class="visually-hidden">'));
        $this->links();
        self::assertSame(['', ''], [$this->type->render([], new PlainBlockContext()), $this->type->renderMarkdown([], new PlainBlockContext())]);
    }

    public function testTheEditorCanNameALinkAndItsIcon(): void
    {
        $html = $this->type->render(['changes' => [['url' => 'https://social.example.org/@library/', 'label' => 'Our Mastodon', 'icon' => 'mastodon']]], new PlainBlockContext());

        self::assertStringContainsString('<span>Our Mastodon</span>', $html);
        self::assertStringContainsString((string) new BlockIconCatalogue(SocialIcons::all())->svg('mastodon'), $html);
        $this->links('https://www.youtube.com/@library', 'https://www.youtube.com/@archive', 'https://youtu.be/');
        self::assertStringContainsString('YouTube (@library)', $this->type->renderMarkdown([], new PlainBlockContext()));
        self::assertStringContainsString('[YouTube](https://youtu.be/)', $this->type->renderMarkdown([], new PlainBlockContext()));
    }

    public function testABrandColourHardToSeeFallsBackToTheTextColour(): void
    {
        $html = $this->type->render(['colour' => 'brand', 'text' => 'hidden'], new PlainBlockContext());

        self::assertStringContainsString('<svg color="#fffc00" ', $html);
        self::assertMatchesRegularExpression('#class="block-social-links__link[^"]* not-on-light-base[^"]*" rel="me" href="https://www.snapchat#', $html, 'yellow on white');
        self::assertDoesNotMatchRegularExpression('#class="block-social-links__link[^"]* not-on-dark-base[^"]*" rel="me" href="https://www.snapchat#', $html, 'yellow on black is fine');
        self::assertStringContainsString('<a class="block-social-links__link" rel="me" href="https://social.example.org/@library">', $html, 'no brand colour, no fallback');
        self::assertSame(['social_links.brand_colour'], array_map(static fn ($issue): string => $issue->rule, $this->type->a11yRules()[0]->check(['colour' => 'brand'])));
        self::assertSame([], $this->type->a11yRules()[0]->check(['colour' => 'brand_badge']));
        $this->links('https://social.example.org/@library');
        self::assertSame([], $this->type->a11yRules()[0]->check(['colour' => 'brand']));
    }

    public function testABadgeKeepsTheBrandColourWithAGlyphThatContrastsWithIt(): void
    {
        $html = $this->type->render(['colour' => 'brand_badge', 'text' => 'hidden'], new PlainBlockContext());

        self::assertStringContainsString('<circle cx="20" cy="20" r="20" fill="#fffc00"/><svg x="10" y="10" width="20" height="20" color="#000000" ', $html);
        self::assertStringContainsString('fill="#0866ff"/><svg x="10" y="10" width="20" height="20" color="#ffffff" ', $html);
        self::assertSame(2, substr_count($html, '<circle cx="20"'), 'the generic icon has no brand');
    }

    public function testALinkWithoutAnyIconKeepsItsText(): void
    {
        $icons = new BlockIconCatalogue();
        $type = new SocialLinksBlock(new SocialLinks($this->database->settings(), $icons), $icons, new ThemeBlockColours(new ThemeLoader()->load(TemplatePaths::defaultTheme())));

        self::assertStringContainsString('href="https://www.facebook.com/library"><span>facebook.com</span></a>', $type->render(['colour' => 'brand'], new PlainBlockContext()));
    }

    private function links(string ...$urls): void
    {
        $this->database->settings()->set(SiteProfile::SAME_AS, implode("\n", $urls));
    }
}
