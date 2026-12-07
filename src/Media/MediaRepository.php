<?php

declare(strict_types=1);

namespace SightPress\Core\Media;

use Doctrine\ORM\EntityManagerInterface;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Contract\MediaLibrary;
use SightPress\Core\Media\Entity\Media;

/**
 * The site's media library, in the site's own database.
 */
final readonly class MediaRepository implements MediaLibrary
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(int $id): ?Media
    {
        return $this->entityManager->find(Media::class, $id);
    }

    public function file(int $id): ?Media
    {
        return $this->find($id);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, Media>
     */
    public function files(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        // Files this request already loaded come from the entity manager; only the others are asked for (H-2.4).
        $files = [];
        $missing = [];
        foreach (array_unique($ids) as $id) {
            $loaded = $this->entityManager->getUnitOfWork()->tryGetById($id, Media::class);
            if ($loaded instanceof Media) {
                $files[$id] = $loaded;
            } else {
                $missing[] = $id;
            }
        }
        if ($missing !== []) {
            /** @var list<Media> $found */
            $found = $this->entityManager->getRepository(Media::class)->findBy(['id' => $missing]);
            foreach ($found as $media) {
                $files[(int) $media->id()] = $media;
            }
        }

        return $files;
    }

    public function findByKey(string $key): ?Media
    {
        if (preg_match(Media::KEY_PATTERN, $key) !== 1) {
            return null;
        }

        return $this->entityManager->getRepository(Media::class)->findOneBy(['key' => $key]);
    }

    public function findByChecksum(string $checksum): ?Media
    {
        return $this->entityManager->getRepository(Media::class)->findOneBy(['checksum' => $checksum]);
    }

    /**
     * A page of the library, newest first.
     *
     * @return list<Media>
     */
    public function newest(int $limit, int $offset = 0): array
    {
        /** @var list<Media> */
        return $this->entityManager->getRepository(Media::class)->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit, $offset);
    }

    /**
     * @return list<Media>
     */
    public function choices(?MediaKind $kind = null, ?string $mimeType = null, int $limit = 200): array
    {
        $criteria = array_filter(['kind' => $kind, 'mimeType' => $mimeType], static fn (mixed $value): bool => $value !== null);

        /** @var list<Media> */
        return $this->entityManager->getRepository(Media::class)->findBy($criteria, ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
    }

    /**
     * The videos that use this file as their captions in some language.
     *
     * @return list<Media>
     */
    public function videosCaptionedBy(int $file): array
    {
        /** @var list<Media> $videos */
        $videos = $this->entityManager->createQuery('SELECT m FROM ' . Media::class . ' m WHERE m.kind = :video AND m.captionTracks IS NOT NULL')
            ->setParameter('video', MediaKind::Video)
            ->getResult();

        return array_values(array_filter($videos, static fn (Media $video): bool => in_array($file, $video->captionFiles(), true)));
    }

    public function count(): int
    {
        return $this->entityManager->getRepository(Media::class)->count();
    }

    /**
     * Saves a new file (which gets its id) or the changes to an existing one.
     */
    public function save(Media $media): void
    {
        $this->entityManager->persist($media);
        $this->entityManager->flush();
    }

    /**
     * Removes the row; the stored files are removed with {@see MediaFiles::delete()}.
     */
    public function remove(Media $media): void
    {
        $this->entityManager->remove($media);
        $this->entityManager->flush();
    }
}
