<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Contract\PageTitle;
use SightPress\Core\Block\Rule\HeroPictureRule;
use SightPress\Core\Block\Type\HeroBlock;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;

#[CoversClass(\SightPress\Core\Block\DefaultBlockValidator::class)]
#[CoversClass(HeroBlock::class)]
#[CoversClass(HeroPictureRule::class)]
#[CoversClass(PageTitle::class)]
#[UsesNamespace('SightPress\Core')]
final class HeroBlockTest extends TestCase
{
    private const array BUTTONS = [['text' => 'Plan <a> visit', 'url' => '/visit', 'style' => 'primary'], ['text' => 'See the books', 'url' => '/books']];

    public function testDescribesItself(): void
    {
        $type = new HeroBlock();

        self::assertSame(['hero', 'Hero', 1, null], [$type->name(), $type->label(), $type->version(), $type->structuredData([], new PlainBlockContext())]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame(['align', 'background', 'width', 'spacing'], array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options));
        self::assertSame([], $type->styles()->variants);
    }

    public function testOnlyText(): void
    {
        $type = new HeroBlock();

        self::assertSame(
            '<div class="block-hero block-hero--text-only"><div class="block-hero__text"><h2 class="block-hero__heading">Read &amp; rest</h2><p class="block-hero__lead">By the river.</p>'
            . '<ul class="block-hero__buttons" role="list"><li><a class="button" href="/visit">Plan &lt;a&gt; visit</a></li><li><a class="button button--secondary" href="/books">See the books</a></li></ul></div></div>',
            $type->render(['heading' => 'Read & rest', 'lead' => 'By the river.', 'layout' => 'text_only', 'media' => 1, 'buttons' => self::BUTTONS], new PlainBlockContext()),
        );
        self::assertStringContainsString('<h1 class="block-hero__heading">A</h1></div>', $type->render(['heading' => 'A', 'heading_is_page_title' => true], new PlainBlockContext()));
        self::assertStringContainsString('<p class="block-hero__buttons"><a class="button button--secondary" href="/books">', $type->render(['heading' => 'A', 'buttons' => [self::BUTTONS[1]]], new PlainBlockContext()));
    }

    public function testAPictureBesideTheTextIsLoadedFirst(): void
    {
        $type = new HeroBlock();
        $html = $type->render(['heading' => 'A', 'layout' => 'image_start', 'media' => 4, 'alt' => 'Boats'], new PlainBlockContext());

        self::assertSame('<div class="block-hero block-hero--image-start"><div class="block-hero__text"><h2 class="block-hero__heading">A</h2></div><div class="block-hero__picture"><img src="https://cdn.example/4" alt="Boats" loading="eager" fetchpriority="high"></div></div>', $html);
        self::assertStringContainsString('block-hero--image-end', $type->render(['heading' => 'A', 'layout' => 'image_end', 'media' => 4], new PlainBlockContext()));
        self::assertStringContainsString('block-hero--text-only', $type->render(['heading' => 'A', 'layout' => 'image_end', 'media' => 4], new PlainBlockContext(['4'])), 'a picture that isn\'t there');
    }

    public function testAPictureBehindTheTextAlwaysHasTheScrimAndIsDecoration(): void
    {
        $html = new HeroBlock()->render(['heading' => 'A', 'layout' => 'image_background', 'media' => 4, 'alt' => 'Boats'], new PlainBlockContext());

        self::assertSame('<div class="block-hero block-hero--image-background"><div class="block-hero__picture"><img src="https://cdn.example/4" alt="" loading="eager" fetchpriority="high"></div><div class="block-hero__scrim"></div><div class="block-hero__text"><h2 class="block-hero__heading">A</h2></div></div>', $html);
    }

    public function testMarkdown(): void
    {
        $type = new HeroBlock();
        $data = ['heading' => 'Read', 'lead' => 'By the river.', 'layout' => 'image_end', 'media' => 4, 'alt' => 'Boats', 'buttons' => self::BUTTONS];

        self::assertSame("## Read\n\nBy the river.\n\n![Boats](https://cdn.example/4)\n\n- [Plan \\<a\\> visit](/visit)\n- [See the books](/books)", $type->renderMarkdown($data, new PlainBlockContext()));
        self::assertSame("# Read\n\n[See the books](https://demo.example/books)", $type->renderMarkdown(['heading' => 'Read', 'layout' => 'image_background', 'media' => 4, 'heading_is_page_title' => true, 'buttons' => [self::BUTTONS[1]]], new BlockFixture()->context()));
    }

    public function testOnlyAPictureBesideTheTextNeedsAltText(): void
    {
        $rules = static function (array $data): array {
            /** @var array<string, mixed> $data */
            return array_merge(...array_map(
                static fn ($rule): array => array_map(static fn ($issue): string => $issue->rule, $rule->check(['heading' => 'A'] + $data)),
                new HeroBlock()->a11yRules(),
            ));
        };

        self::assertSame(['image.alt_missing'], $rules(['layout' => 'image_start', 'media' => 4]));
        self::assertSame([], $rules(['layout' => 'image_end', 'media' => 4, 'alt' => 'Boats on the water']));
        self::assertSame([], $rules(['layout' => 'image_background', 'media' => 4]));
        self::assertSame([], $rules(['layout' => 'image_start']));
    }

    public function testOnlyTheFirstBlockOfAPageCanBeItsTitle(): void
    {
        $validator = new BlockFixture([new HeroBlock()])->validator();
        $hero = ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'A', 'layout' => 'text_only', 'heading_is_page_title' => true]];
        $plain = ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'B', 'layout' => 'text_only']];

        self::assertCount(2, $validator->validate([$hero, $plain])->blocks);
        foreach ([[$plain, $hero], [$hero, $hero], [['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [$hero]], ['blocks' => []]]]]]] as $blocks) {
            try {
                $validator->validate($blocks);
                self::fail('Two titles were accepted.');
            } catch (InvalidBlocks $invalid) {
                self::assertStringEndsWith('/data/heading_is_page_title', $invalid->violations[0]->pointer);
                self::assertSame('Only the first block of the page can be its title. Move this block to the top, or untick this.', (string) $invalid->violations[0]->message);
            }
        }
        self::assertTrue(PageTitle::inContent([$hero]));
        self::assertFalse(PageTitle::inContent([$plain, $hero]));
        self::assertFalse(PageTitle::inContent([]));
        self::assertSame('<h2 class="block-hero__heading">A</h2>', PageTitle::demote('<h1 class="block-hero__heading">A</h1>'));
    }
}
