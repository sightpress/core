<?php

declare(strict_types=1);

namespace SightPress\Core\Theme\Preview;

use JsonException;
use SightPress\Core\Theme\ThemeException;
use SightPress\Theme\Preview\PreviewPage;

/**
 * The preview page of `theme-interface` (`page.json`) filled in for one theme: the preview variables replaced by the
 * theme's values, the media roles (`@picture` …) by the ids of core's sample files, and each section turned into a
 * level-2 heading followed by its blocks, ready to be saved as a page. Samples of block types core doesn't have (yet)
 * are left out, and so is a section with nothing else. The page opens with a `hero` block whose heading is the
 * page's title.
 */
final readonly class PreviewContent
{
    private const int LEAD_MAX = 300;

    /**
     * @param non-empty-string                                                     $siteName
     * @param non-empty-string                                                     $tagline
     * @param list<array{id: non-empty-string, heading: non-empty-string}>         $sections in order
     * @param list<array<string, mixed>>                                           $blocks   the page's blocks
     * @param array{email?: string, phone?: string, address?: string, profiles?: list<string>, ...} $profile the site's profile
     */
    public function __construct(
        public string $siteName,
        public string $tagline,
        public array $sections,
        public array $blocks,
        public array $profile = [],
    ) {
    }

    /**
     * @param array<string, int> $media media id by role ({@see PreviewPage::MEDIA})
     * @param list<string>|null  $types the block types core has; null for every type of the page
     *
     * @throws ThemeException when the page can't be read or names a variable or a role core doesn't know
     */
    public static function build(PreviewTheme $theme, array $media, ?string $file = null, ?array $types = null): self
    {
        $file ??= PreviewPage::file();
        $json = is_file($file) ? (string) file_get_contents($file) : '';
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ThemeException(sprintf('The preview page %s can\'t be read: %s.', $file, $exception->getMessage()), 0, $exception);
        }
        /** @var array{site: array{name: non-empty-string, tagline: non-empty-string, email?: string, phone?: string, address?: string, profiles?: list<string>}, hero: array{type: string, version: int, data: array<string, mixed>}, sections: list<array{id: non-empty-string, heading: non-empty-string, blocks: list<array<string, mixed>>}>} $page */
        $page = self::fill(is_array($data) ? $data : [], $theme, $media);

        $known = static fn (array $block): bool => $types === null || in_array($block['type'] ?? null, $types, true);
        $hero = $page['hero'];
        // A hero's lead is short; a theme's description may be longer.
        $lead = $hero['data']['lead'] ?? null;
        if (is_string($lead) && mb_strlen($lead) > self::LEAD_MAX) {
            $hero['data']['lead'] = mb_substr($lead, 0, self::LEAD_MAX - 1) . '…';
        }
        $sections = [];
        $blocks = $known($hero) ? [$hero] : [];
        foreach ($page['sections'] as $section) {
            $shown = array_values(array_filter($section['blocks'], $known));
            if ($shown === []) {
                continue;
            }
            $sections[] = ['id' => $section['id'], 'heading' => $section['heading']];
            $blocks[] = ['type' => 'heading', 'version' => 1, 'data' => ['text' => $section['heading'], 'level' => 2]];
            array_push($blocks, ...$shown);
        }

        $site = $page['site'];

        return new self($site['name'], $site['tagline'], $sections, $blocks, $site);
    }

    /**
     * @param array<string, int> $media
     */
    private static function fill(mixed $value, PreviewTheme $theme, array $media): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::fill($item, $theme, $media), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('/^@([a-z_]+)$/', $value, $role) === 1) {
            return $media[$role[1]] ?? throw new ThemeException(sprintf('The preview page names the sample file "@%s", which core doesn\'t have.', $role[1]));
        }

        return (string) preg_replace_callback(
            '/\{\{\s*theme\.([a-z_]+)\s*\}\}/',
            static fn (array $match): string => $theme->variable($match[1]),
            $value,
        );
    }
}
