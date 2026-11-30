<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Theme\Preview;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\Theme\Preview\PreviewContent;
use SightPress\Core\Theme\Preview\PreviewTheme;
use SightPress\Core\Theme\ThemeException;
use SightPress\Theme\Preview\PreviewPage;

#[CoversClass(PreviewContent::class)]
#[UsesNamespace('SightPress\Core\Theme')]
final class PreviewContentTest extends TestCase
{
    private const array MEDIA = ['picture' => 1, 'captions' => 2, 'video' => 3, 'audio' => 4, 'document' => 5];

    public function testFillsInThePageOfTheContract(): void
    {
        $content = PreviewContent::build(self::theme(), self::MEDIA);

        self::assertSame('Riverside Reading Room', $content->siteName);
        self::assertNotSame('', $content->tagline);
        self::assertStringStartsWith('Download', $content->button['label']);
        self::assertSame(['Download Harbour', 'https://acme.example/harbour'], [$content->button['accessible_name'], $content->button['url']]);
        self::assertSame(['text', 'media', 'layout', 'sound', 'contact', 'around'], array_values(array_diff(array_column($content->sections, 'id'), ['code'])));
        self::assertContains(['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Text and buttons', 'level' => 2]], $content->blocks);
        $json = (string) json_encode($content->blocks);
        self::assertStringNotContainsString('{{', $json);
        self::assertStringNotContainsString('"@', $json);
        self::assertStringContainsString('"media":1', $json);
        self::assertStringContainsString('"captions":2', $json);
    }

    public function testLeavesOutTypesCoreDoesNotHave(): void
    {
        $directory = new TemporaryDirectory();
        try {
            $block = static fn (string $type): array => ['type' => $type, 'version' => 1, 'data' => ['text' => $type]];
            $file = $directory->write('page.json', (string) json_encode([
                'site' => ['name' => 'Site', 'tagline' => 'Line', 'email' => 'hello@example.org', 'profiles' => ['https://example.org/me']],
                'hero' => ['type' => 'hero', 'version' => 1, 'data' => ['buttons' => [['text' => 'Download {{ theme.name }}', 'url' => '{{ theme.download_url }}']]]],
                'sections' => [
                    ['id' => 'a', 'heading' => 'A', 'blocks' => [$block('quote'), $block('table')]],
                    ['id' => 'b', 'heading' => 'B', 'blocks' => [$block('table')]],
                ],
            ]));
            $some = PreviewContent::build(self::theme(), [], $file, ['heading', 'quote']);
            $all = PreviewContent::build(self::theme(), [], $file);

            self::assertSame([['id' => 'a', 'heading' => 'A']], $some->sections);
            self::assertSame(['heading', 'quote'], array_column($some->blocks, 'type'));
            self::assertSame(['hero', 'heading', 'quote', 'table', 'heading', 'table'], array_column($all->blocks, 'type'));
            self::assertSame(['label' => 'Download Harbour', 'accessible_name' => 'Download Harbour', 'url' => 'https://acme.example/harbour'], $some->button);
            self::assertSame('hello@example.org', $some->profile['email'] ?? null);
            self::assertSame(['https://example.org/me'], $some->profile['profiles'] ?? null);
        } finally {
            $directory->remove();
        }
    }

    public function testTakesTheOpeningBandOfAnOlderPage(): void
    {
        $directory = new TemporaryDirectory();
        try {
            $file = $directory->write('page.json', (string) json_encode(['site' => ['name' => 'Site', 'tagline' => 'Line'], 'hero' => ['button' => ['label' => 'Get', 'accessible_name' => 'Get it', 'url' => '/']], 'sections' => []]));
            $content = PreviewContent::build(self::theme(), [], $file);

            self::assertSame(['label' => 'Get', 'accessible_name' => 'Get it', 'url' => '/'], $content->button);
            self::assertSame([], $content->blocks);
        } finally {
            $directory->remove();
        }
    }

    public function testEveryCoreSampleFileIsNeeded(): void
    {
        $this->expectExceptionObject(new ThemeException('The preview page names the sample file "@document", which core doesn\'t have.'));
        PreviewContent::build(self::theme(), array_diff_key(self::MEDIA, ['document' => true]));
    }

    public function testRefusesAPageThatIsNotJson(): void
    {
        $directory = new TemporaryDirectory();
        try {
            $file = $directory->write('page.json', '{');
            $this->expectException(ThemeException::class);
            $this->expectExceptionMessage('The preview page ' . $file . ' can\'t be read');
            PreviewContent::build(self::theme(), self::MEDIA, $file);
        } finally {
            $directory->remove();
        }
    }

    public function testUsesThePageOfTheContractByDefault(): void
    {
        self::assertEquals(PreviewContent::build(self::theme(), self::MEDIA, PreviewPage::file()), PreviewContent::build(self::theme(), self::MEDIA));
    }

    private static function theme(): PreviewTheme
    {
        return new PreviewTheme('acme-harbour', 'Harbour', 'Calm blues.', '1.0.0', 'https://acme.example/harbour', '/themes/harbour');
    }
}
