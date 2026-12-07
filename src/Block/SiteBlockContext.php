<?php

declare(strict_types=1);

namespace SightPress\Core\Block;

use Closure;
use SightPress\Core\Template\Format\IntlLocaleFormats;
use SightPress\Core\Template\ImageLoading;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Block\Contract\HttpBlockContext;
use SightPress\Core\Block\Contract\PlaceholderPage;
use SightPress\Core\Media\Contract\MediaFile;
use SightPress\Core\Media\Contract\MediaFormats;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Contract\MediaLibrary;
use SightPress\Core\Media\Contract\MediaUrlGenerator;

/**
 * Where blocks are rendered on a site: the locale, the site's address and its media library. Core's own block
 * types also use it to render the blocks inside columns, to get a picture's sizes and a file's type and size; files
 * are looked up once for the whole page ({@see preload()}). When the page is rendered for a visitor it carries the
 * request, for blocks with forms. While the renderer renders the page's blocks it says which one it is on
 * ({@see rendering()}), so pictures know when to load ({@see imageLoading()}, ADR-0099).
 */
final class SiteBlockContext implements HttpBlockContext
{
    /**
     * How many of the page's own blocks open it: its first picture is its main one only if it is in one of them
     * (a heading, a paragraph and another heading often come before it). Further down, pictures wait until the
     * reader scrolls near them.
     */
    public const int OPENING_BLOCKS = 4;

    /** @var array<int, MediaFile|null> */
    private array $files = [];

    /** How deep in the page's blocks the renderer is: 0 outside them, 1 in the page's own, 2 inside columns. */
    private int $depth = 0;

    /** Which of the page's own blocks is being rendered, from 0. */
    private int $block = 0;

    /** Its width choice ({@see \SightPress\Module\Block\BlockOption::Width}), null for the default. */
    private ?string $width = null;

    private bool $mainPictureGiven = false;

    /** @var array<string, int> how many ids each prefix has given out */
    private array $ids = [];

    /**
     * @param non-empty-string $locale
     * @param string           $baseUrl      scheme and host, without a trailing slash
     * @param string           $localePrefix `''` for the site's default locale, otherwise for example `/pt-br`
     */
    public function __construct(
        private readonly string $locale,
        private readonly string $baseUrl,
        private readonly string $localePrefix,
        private readonly MediaLibrary $media,
        private readonly MediaUrlGenerator $urls,
        private readonly DefaultBlockRenderer $renderer,
        private readonly MediaFormats $formats,
        private readonly ?ServerRequestInterface $request = null,
        private readonly PlaceholderPage $page = new PlaceholderPage(''),
    ) {
    }

    /**
     * The page placeholders are filled in for, and who is reading it, when that may be shown.
     */
    public function page(): PlaceholderPage
    {
        return $this->page;
    }

    public function request(): ?ServerRequestInterface
    {
        return $this->request;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function absoluteUrl(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if ($path === '/' && $this->localePrefix !== '') {
            return $this->baseUrl . $this->localePrefix;
        }

        return $this->baseUrl . $this->localePrefix . $path;
    }

    /**
     * A link from content as an absolute URL: addresses on the site (`/about`) get the site's scheme and host;
     * `https:`, `mailto:`, `tel:` and `#…` links stay as they are.
     */
    public function linkUrl(string $href): string
    {
        return str_starts_with($href, '/') && !str_starts_with($href, '//') ? $this->baseUrl . $href : $href;
    }

    public function mediaUrl(string $mediaId, ?string $variant = null): ?string
    {
        $file = preg_match('/^[1-9][0-9]{0,18}$/', $mediaId) === 1 ? $this->file((int) $mediaId) : null;
        if ($file === null) {
            return null;
        }
        $width = $variant !== null && preg_match('/^([1-9][0-9]{0,4})w$/', $variant, $match) === 1 ? (int) $match[1] : null;
        $url = $this->urls->url($file, $width);
        $url = str_starts_with($url, '/') ? $this->baseUrl . $url : $url;

        return $url === '' ? null : $url;
    }

    /**
     * The address of a captions file on the page's own origin, which is the only place a `<track>` loads from without
     * CORS, also when the site's other files are on a CDN or the page is on another of the site's domains.
     */
    public function captionsUrl(MediaFile $file): string
    {
        return $this->urls->siteUrl($file);
    }

    /**
     * A published picture, with what an `<img>` needs.
     *
     * @return array{src: string, srcset: string, width: ?int, height: ?int}|null
     */
    public function image(int $id): ?array
    {
        $file = $this->file($id);
        if ($file === null || $file->kind() !== MediaKind::Image) {
            return null;
        }

        return ['src' => $this->urls->url($file), 'srcset' => $this->urls->srcset($file), 'width' => $file->width(), 'height' => $file->height()];
    }

    /**
     * Renders block number `$index` of a list with `$render`. For the page's own blocks (not those inside columns)
     * it remembers which one it is on and how wide it is, for {@see imageLoading()} and {@see blockWidth()}.
     *
     * @param Closure(): string $render
     * @param ?string           $width  the block's width choice (`content`, `wide`, `full`), null for the default
     */
    public function rendering(int $index, Closure $render, ?string $width = null): string
    {
        if ($this->depth === 0) {
            $this->block = $index;
            $this->width = $width;
        }
        ++$this->depth;
        try {
            return $render();
        } finally {
            --$this->depth;
        }
    }

    /**
     * The width choice of the page's block being rendered (`content`, `wide` or `full`), null for the default or
     * outside the renderer: pictures say with it how wide they are shown.
     */
    public function blockWidth(): ?string
    {
        return $this->depth === 0 ? null : $this->width;
    }

    /**
     * When a picture loads (ADR-0099): the page's first picture loads at once and first if it is in one of the
     * {@see OPENING_BLOCKS}, because it is likely the largest thing people see; a hero's picture there loads at once
     * too. Every other picture waits until the reader scrolls near it, also a hero's further down the page, which
     * nobody sees on opening it. Outside the renderer the picture's place isn't known, so only a hero's picture loads
     * first.
     */
    public function imageLoading(bool $hero = false): ImageLoading
    {
        if ($this->depth === 0) {
            return $hero ? ImageLoading::Priority : ImageLoading::Lazy;
        }
        if ($this->block >= self::OPENING_BLOCKS) {
            return ImageLoading::Lazy;
        }
        if (!$this->mainPictureGiven) {
            $this->mainPictureGiven = true;

            return ImageLoading::Priority;
        }

        return $hero ? ImageLoading::Eager : ImageLoading::Lazy;
    }

    /**
     * Type and size of a file for people, in the content's locale: "PDF, 2.3 MB", "Word, 840 KB".
     */
    public function fileDetails(MediaFile $file): string
    {
        $label = $this->formats->label($file->mimeType()) ?? strtoupper(pathinfo($file->fileName(), PATHINFO_EXTENSION));
        return $label . ', ' . new IntlLocaleFormats($this->locale, 'UTC')->fileSize($file->size());
    }

    /**
     * Looks up the published files with these ids in one go.
     *
     * @param list<int> $ids
     */
    public function preload(array $ids): void
    {
        $ids = array_values(array_diff(array_unique($ids), array_keys($this->files)));
        if ($ids === []) {
            return;
        }
        $found = $this->media->files($ids);
        foreach ($ids as $id) {
            $this->files[$id] = isset($found[$id]) && $found[$id]->isPublished() ? $found[$id] : null;
        }
    }

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    public function renderHtml(array $blocks): string
    {
        return $this->renderer->html($blocks, $this);
    }

    /**
     * @param list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}> $blocks
     */
    public function renderMarkdown(array $blocks): string
    {
        return $this->renderer->markdown($blocks, $this);
    }

    /**
     * An id no other block of the page has, for example `table-1` then `table-2`, also for blocks inside columns
     * (they are rendered with the same context).
     */
    public function uniqueId(string $prefix): string
    {
        $this->ids[$prefix] = ($this->ids[$prefix] ?? 0) + 1;

        return $prefix . '-' . $this->ids[$prefix];
    }

    /**
     * A published file of the media library, or null.
     */
    public function file(int $id): ?MediaFile
    {
        $this->preload([$id]);

        return $this->files[$id];
    }
}
