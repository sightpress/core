<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\DefaultBlockRenderer;
use SightPress\Core\Block\SiteBlockContext;
use SightPress\Core\Block\Type\GalleryBlock;
use SightPress\Core\Block\Type\HeroBlock;
use SightPress\Core\Block\Type\ImageBlock;
use SightPress\Core\Template\ImageAttributes;
use SightPress\Core\Template\ImageLoading;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;

/**
 * The golden table of ADR-0099: for each block with pictures and each place on the page, the attributes its
 * pictures get (how wide they are shown, their size, and when they load). The picture's address, copies and alt text
 * are left out; ImageBlockTest, HeroBlockTest and GalleryBlockTest check those.
 */
#[CoversClass(SiteBlockContext::class)]
#[CoversClass(DefaultBlockRenderer::class)]
#[CoversClass(ImageBlock::class)]
#[CoversClass(HeroBlock::class)]
#[CoversClass(GalleryBlock::class)]
#[CoversClass(ImageAttributes::class)]
#[CoversClass(ImageLoading::class)]
#[UsesNamespace('SightPress\Core')]
final class PictureLoadingGoldenTest extends TestCase
{
    private const string MAIN = 'loading=eager fetchpriority=high';
    private const string EAGER = 'loading=eager decoding=async';
    private const string LAZY = 'loading=lazy decoding=async';
    private const string CONTENT = '(max-width: 52rem) 100vw, 50rem';
    private const string WIDE = '(max-width: 74rem) 100vw, 72rem';
    private const string HALF = '(max-width: 40rem) 100vw, (max-width: 52rem) 50vw, 20rem';
    private const string WIDE_HALF = '(max-width: 40rem) 100vw, (max-width: 74rem) 50vw, 36rem';
    private const string FULL_HALF = '(max-width: 40rem) 100vw, 50vw';
    private const string GALLERY = '(max-width: 40rem) 100vw, 16rem';

    /**
     * @return iterable<string, array{list<string|array{0: string, 1?: array<string, string>}>, list<string>}>
     */
    public static function pages(): iterable
    {
        // Each page: its blocks, by kind ('text' is a paragraph), optionally with styles; then each picture's
        // attributes, in the order they are on the page.
        yield 'image, first block' => [['image'], [self::CONTENT . ' | ' . self::MAIN]];
        yield 'image after a heading, a paragraph and a heading' => [['heading', 'text', 'heading', 'image'], [self::CONTENT . ' | ' . self::MAIN]];
        yield 'image after four blocks' => [['heading', 'text', 'heading', 'text', 'image'], [self::CONTENT . ' | ' . self::LAZY]];
        yield 'two images' => [['image', 'image'], [self::CONTENT . ' | ' . self::MAIN, self::CONTENT . ' | ' . self::LAZY]];
        yield 'wide image' => [[['image', ['width' => 'wide']]], [self::WIDE . ' | ' . self::MAIN]];
        yield 'full-width image' => [[['image', ['width' => 'full']]], ['100vw | ' . self::MAIN]];
        yield 'image as wide as the text' => [[['image', ['width' => 'content']]], [self::CONTENT . ' | ' . self::MAIN]];
        yield 'hero beside the text, first block' => [['hero_end'], [self::HALF . ' | ' . self::MAIN]];
        yield 'hero behind the text, first block' => [['hero_background'], [self::CONTENT . ' | ' . self::MAIN]];
        yield 'wide hero behind the text' => [[['hero_background', ['width' => 'wide']]], [self::WIDE . ' | ' . self::MAIN]];
        yield 'wide hero beside the text' => [[['hero_end', ['width' => 'wide']]], [self::WIDE_HALF . ' | ' . self::MAIN]];
        yield 'full-width hero beside the text' => [[['hero_end', ['width' => 'full']]], [self::FULL_HALF . ' | ' . self::MAIN]];
        yield 'image, then a hero near the top' => [['image', 'hero_end'], [self::CONTENT . ' | ' . self::MAIN, self::HALF . ' | ' . self::EAGER]];
        yield 'hero further down the page' => [['heading', 'text', 'heading', 'text', 'hero_end'], [self::HALF . ' | ' . self::LAZY]];
        yield 'text-only hero, then an image' => [['hero_text', 'image'], [self::CONTENT . ' | ' . self::MAIN]];
        yield 'gallery, first block' => [['gallery'], [self::GALLERY . ' | ' . self::MAIN, self::GALLERY . ' | ' . self::LAZY]];
        yield 'gallery after four blocks' => [['heading', 'text', 'heading', 'text', 'gallery'], [self::GALLERY . ' | ' . self::LAZY, self::GALLERY . ' | ' . self::LAZY]];
        yield 'image in columns, first block' => [['columns'], [self::CONTENT . ' | ' . self::MAIN]];
        yield 'image in wide columns' => [[['columns', ['width' => 'wide']]], [self::WIDE . ' | ' . self::MAIN]];
        yield 'image in columns after four blocks' => [['heading', 'text', 'heading', 'text', 'columns'], [self::CONTENT . ' | ' . self::LAZY]];
        yield 'image after columns' => [['columns', 'image'], [self::CONTENT . ' | ' . self::MAIN, self::CONTENT . ' | ' . self::LAZY]];
    }

    /**
     * @param list<string|array{0: string, 1?: array<string, string>}> $kinds
     * @param list<string>                                              $expected
     */
    #[DataProvider('pages')]
    public function testEachPictureGetsItsAttributes(array $kinds, array $expected): void
    {
        $fixture = new BlockFixture([new GalleryBlock()]);
        $id = $fixture->addMedia(variants: [320, 640]);
        $blocks = array_map(static fn (string|array $kind): array => self::block($kind, $id), $kinds);

        self::assertSame($expected, self::pictures($fixture->renderer()->html($blocks, $fixture->context())));
    }

    public function testOutsideThePageOnlyAHerosPictureLoadsFirst(): void
    {
        $fixture = new BlockFixture();
        $id = $fixture->addMedia();
        $context = $fixture->context();

        self::assertSame([self::CONTENT . ' | ' . self::LAZY], self::pictures(new ImageBlock()->render(['media' => $id, 'alt' => 'Boats'], $context)));
        self::assertSame([self::HALF . ' | ' . self::MAIN], self::pictures(new HeroBlock()->render(['heading' => 'A', 'layout' => 'image_end', 'media' => $id, 'alt' => 'Boats'], $context)));
        self::assertSame(['- | ' . self::LAZY], self::pictures(new ImageBlock()->render(['media' => 3, 'alt' => 'A'], new PlainBlockContext())));
        self::assertSame(['- | ' . self::MAIN], self::pictures(new HeroBlock()->render(['heading' => 'A', 'layout' => 'image_end', 'media' => 3, 'alt' => 'A'], new PlainBlockContext())));
    }

    public function testAPictureThatIsntThereLeavesTheMainPlaceToTheNextOne(): void
    {
        $fixture = new BlockFixture();
        $id = $fixture->addMedia();
        $draft = $fixture->addMedia(published: false);
        $blocks = [self::block('image', $draft), self::block('image', $id)];

        self::assertSame([self::CONTENT . ' | ' . self::MAIN], self::pictures($fixture->renderer()->html($blocks, $fixture->context())));
    }

    public function testTheContextKeepsItsPlaceWhenABlockFails(): void
    {
        $context = new BlockFixture()->context();

        try {
            $context->rendering(5, static fn (): string => throw new \RuntimeException('broken'));
        } catch (\RuntimeException) {
        }

        self::assertNull($context->blockWidth());
        self::assertSame(ImageLoading::Lazy, $context->imageLoading());
        self::assertSame('x', $context->rendering(0, static fn (): string => 'x', 'wide'));
    }

    /**
     * @param string|array{0: string, 1?: array<string, string>} $kind
     *
     * @return array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}
     */
    private static function block(string|array $kind, int $id): array
    {
        [$name, $styles] = is_array($kind) ? [$kind[0], $kind[1] ?? []] : [$kind, []];
        $block = match ($name) {
            'heading' => ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Visit', 'level' => 2]],
            'text' => ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Open every day.</p>']],
            'image' => ['type' => 'image', 'version' => 1, 'data' => ['media' => $id, 'alt' => 'Boats']],
            'hero_end' => ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'Welcome', 'layout' => 'image_end', 'media' => $id, 'alt' => 'Boats']],
            'hero_background' => ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'Welcome', 'layout' => 'image_background', 'media' => $id]],
            'hero_text' => ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'Welcome', 'layout' => 'text_only']],
            'gallery' => ['type' => 'gallery', 'version' => 1, 'data' => ['images' => [['media' => $id, 'alt' => 'Boats'], ['media' => $id, 'decorative' => true]]]],
            'columns' => ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [
                ['blocks' => [['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Boats.</p>']]]],
                ['blocks' => [['type' => 'image', 'version' => 1, 'data' => ['media' => $id, 'alt' => 'Boats']]]],
            ]]],
            default => throw new \LogicException($name),
        };

        return $styles === [] ? $block : $block + ['styles' => $styles];
    }

    /**
     * Each `<img>` as "sizes | loading attributes", with its size checked on the way.
     *
     * @return list<string>
     */
    private static function pictures(string $html): array
    {
        preg_match_all('/<img ([^>]*)>/', $html, $images);
        $pictures = [];
        foreach ($images[1] as $attributes) {
            preg_match_all('/(\w+)="([^"]*)"/', $attributes, $pairs, PREG_SET_ORDER);
            $values = array_column($pairs, 2, 1);
            if (isset($values['srcset'])) {
                self::assertSame(['1280', '640'], [$values['width'] ?? null, $values['height'] ?? null], 'every picture of the library has its size');
            }
            $loading = array_filter(['loading', 'fetchpriority', 'decoding'], static fn (string $name): bool => isset($values[$name]));
            $pictures[] = ($values['sizes'] ?? '-') . ' | ' . implode(' ', array_map(static fn (string $name): string => $name . '=' . $values[$name], $loading));
        }

        return $pictures;
    }
}
