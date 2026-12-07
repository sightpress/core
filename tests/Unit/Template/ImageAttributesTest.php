<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\ImageAttributes;
use SightPress\Core\Template\ImageLoading;

#[CoversClass(ImageAttributes::class)]
#[CoversClass(ImageLoading::class)]
final class ImageAttributesTest extends TestCase
{
    public function testWritesTheAttributesOfAPicture(): void
    {
        self::assertSame(
            'src="/a.jpg" srcset="/320w/a.jpg 320w, /a.jpg 640w" sizes="(max-width: 40rem) 100vw, 20rem" width="640" height="480" alt="Boats &amp; &quot;nets&quot;" loading="eager" fetchpriority="high"',
            ImageAttributes::html('/a.jpg', 640, 480, ImageLoading::Priority, '/320w/a.jpg 320w, /a.jpg 640w', '(max-width: 40rem) 100vw, 20rem', 'Boats & "nets"'),
        );
        self::assertSame('src="/a.jpg" loading="lazy" decoding="async"', ImageAttributes::html('/a.jpg', null, 480, ImageLoading::Lazy), 'no size without both, no sizes without copies, no alt when the caller writes it');
        self::assertSame('src="/a.jpg" alt="" loading="eager" decoding="async"', ImageAttributes::html('/a.jpg', 0, 0, ImageLoading::Eager, alt: ''));
    }

    public function testTemplatesGiveAPictureAndOptions(): void
    {
        self::assertSame(
            'src="/logo.svg" width="200" height="50" alt="Riverside" loading="lazy" decoding="async"',
            ImageAttributes::forTemplate(['url' => '/logo.svg', 'width' => 200, 'height' => '50', 'alt' => 'Riverside']),
        );
        self::assertSame(
            'src="/p.jpg" srcset="/p.jpg 800w" sizes="30rem" alt="" loading="eager" fetchpriority="high"',
            ImageAttributes::forTemplate(['src' => '/p.jpg', 'srcset' => '/p.jpg 800w', 'width' => 'wide', 'alt' => 'ignored'], ['loading' => 'priority', 'sizes' => '30rem', 'alt' => '']),
        );
        self::assertSame('src="/p.jpg" srcset="/p.jpg 800w" sizes="100vw" alt="7" loading="lazy" decoding="async"', ImageAttributes::forTemplate(['url' => '/p.jpg', 'srcset' => '/p.jpg 800w', 'alt' => 7, 'height' => 3.5]));
        self::assertSame('src="/p.jpg" loading="lazy" decoding="async"', ImageAttributes::forTemplate(['url' => '/p.jpg', 'alt' => ['x']], ['loading' => 7]));
    }

    public function testMistakesInATemplateAreClear(): void
    {
        $messages = [];
        foreach ([
            static fn (): string => ImageAttributes::forTemplate(null),
            static fn (): string => ImageAttributes::forTemplate(['url' => '']),
            static fn (): string => ImageAttributes::forTemplate(['url' => '/a.jpg'], ['loading' => 'soon']),
            static fn (): string => ImageAttributes::forTemplate(['url' => '/a.jpg'], ['sizes' => '']),
        ] as $call) {
            try {
                $call();
            } catch (InvalidArgumentException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertCount(4, $messages);
        self::assertStringContainsString('needs a picture with a "url"', $messages[1]);
        self::assertStringContainsString('"lazy", "eager" or "priority"', $messages[2]);
        self::assertStringContainsString('"sizes" option', $messages[3]);
    }
}
