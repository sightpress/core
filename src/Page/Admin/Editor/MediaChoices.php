<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use SightPress\Core\Template\Message;
use SightPress\Core\Block\Contract\BlockSchema;
use SightPress\Core\Media\Contract\MediaFile;
use SightPress\Core\Media\Contract\MediaFormats;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Contract\MediaLibrary;

/**
 * The files of the media library a media field can use, as choices for a select: pictures for an image, WebVTT
 * files for captions, and so on, newest first. Each choice names the file and its type, and says when the file
 * isn't published yet.
 */
final class MediaChoices
{
    /** Keys under which blocks keep a media library file's id. */
    private const array MEDIA_KEYS = ['media', 'poster', 'captions', 'sign_language'];

    /** @var array<string, array<int, string|Message>> */
    private array $byFormat = [];

    /** @var array<int, string|Message> labels of files looked up by id, for fields whose file isn't among the newest */
    private array $known = [];

    public function __construct(
        private readonly MediaLibrary $library,
        private readonly MediaFormats $formats,
    ) {
    }

    /**
     * @param int|null $current the file chosen now, kept even when it isn't among the newest
     *
     * @return array<int, string|Message> file id => label
     */
    public function for(string $format, ?int $current = null): array
    {
        if (!isset($this->byFormat[$format])) {
            [$kind, $mimeType] = match ($format) {
                BlockSchema::FORMAT_IMAGE => [MediaKind::Image, null],
                BlockSchema::FORMAT_VIDEO => [MediaKind::Video, null],
                BlockSchema::FORMAT_AUDIO => [MediaKind::Audio, null],
                BlockSchema::FORMAT_DOCUMENT => [MediaKind::Document, null],
                BlockSchema::FORMAT_CAPTIONS => [MediaKind::Document, 'text/vtt'],
                default => [null, null],
            };
            $this->byFormat[$format] = [];
            foreach ($this->library->choices($kind, $mimeType) as $file) {
                $this->byFormat[$format][(int) $file->id()] = $this->label($file);
            }
        }
        $choices = $this->byFormat[$format];
        if ($current !== null && !isset($choices[$current])) {
            $this->preload([$current]);
            $choices[$current] = $this->known[$current];
        }

        return $choices;
    }

    /**
     * Looks up, in one query, every file the blocks use (also inside other blocks), so a page whose pictures aren't
     * among the newest files doesn't ask for them one by one (H-2.4).
     *
     * @param array<mixed> $blocks
     */
    public function preloadBlocks(array $blocks): void
    {
        $this->preload(self::ids($blocks));
    }

    /**
     * @param list<int> $ids
     */
    private function preload(array $ids): void
    {
        $missing = array_values(array_diff(array_unique($ids), array_keys($this->known)));
        if ($missing === []) {
            return;
        }
        $files = $this->library->files($missing);
        foreach ($missing as $id) {
            $this->known[$id] = isset($files[$id]) ? $this->label($files[$id]) : new Message('File {current} (no longer in the media library)', ['current' => (string) $id]);
        }
    }

    /**
     * @param array<mixed> $value
     *
     * @return list<int>
     */
    private static function ids(array $value): array
    {
        $ids = [];
        foreach ($value as $key => $item) {
            if (is_int($item) && $item > 0 && in_array($key, self::MEDIA_KEYS, true)) {
                $ids[] = $item;
            } elseif (is_array($item)) {
                $ids = [...$ids, ...self::ids($item)];
            }
        }

        return $ids;
    }

    private function label(MediaFile $file): Message
    {
        $values = ['name' => $file->originalName(), 'type' => $this->formats->label($file->mimeType()) ?? $file->mimeType()];

        return $file->isPublished() ? new Message('{name} ({type})', $values) : new Message('{name} ({type}), not published yet', $values);
    }
}
