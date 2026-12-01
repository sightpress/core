<?php

declare(strict_types=1);

namespace SightPress\Core\Page;

use Doctrine\ORM\EntityManagerInterface;
use SightPress\Core\Block\Contract\MediaTexts;
use SightPress\Core\Block\Contract\PlaceholderPage;
use SightPress\Core\Block\Contract\TextDetails;
use SightPress\Core\Page\Contract\IndexedPage;
use SightPress\Core\Page\Contract\PageIndex;
use SightPress\Core\Page\Entity\PageTranslation;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Site\Contract\SiteVisibility;

/**
 * The published pages, from one query of their translations: those in the site's languages that aren't drafts of
 * their own. A page is public when it and the site are ({@see SiteVisibility}).
 */
final readonly class PageIndexQuery implements PageIndex
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PageAddresses $addresses,
        private Site $site,
        private MediaTexts $texts,
        private SiteSettings $settings,
        private TextDetails $details,
    ) {
    }

    public function published(): array
    {
        /** @var list<PageTranslation> $translations */
        $translations = $this->entityManager->createQueryBuilder()
            ->select('t', 'p')
            ->from(PageTranslation::class, 't')
            ->join('t.page', 'p')
            ->where('p.state = :state')
            ->andWhere('t.draft = :draft')
            ->andWhere('t.locale IN (:locales)')
            ->setParameter('state', PageState::Published)
            ->setParameter('draft', false)
            ->setParameter('locales', $this->site->locales)
            ->getQuery()
            ->getResult();

        $this->texts->preload(array_map(static fn (PageTranslation $translation): array => $translation->blocks(), $translations));
        $ids = [];
        foreach ($translations as $translation) {
            $ids[(int) $translation->page()->id()] = true;
        }
        // A published page under one that isn't published yet is still listed, at the top.
        $children = [];
        foreach ($translations as $translation) {
            $page = $translation->page();
            $parent = $page->parent()?->id() ?? 0;
            $children[isset($ids[$parent]) ? $parent : 0][(int) $page->id()][$translation->locale()] = $translation;
        }
        $entries = [];
        $walk = function (int $parent) use (&$walk, &$entries, $children): void {
            $pages = $children[$parent] ?? [];
            uksort($pages, static fn (int $a, int $b): int => [reset($pages[$a])->page()->position(), $a] <=> [reset($pages[$b])->page()->position(), $b]);
            foreach ($pages as $id => $locales) {
                uksort($locales, fn (string $a, string $b): int => [$a !== $this->site->defaultLocale, $a] <=> [$b !== $this->site->defaultLocale, $b]);
                foreach ($locales as $translation) {
                    $entries[] = $this->entry($translation);
                }
                $walk($id);
            }
        };
        $walk(0);

        return $entries;
    }

    private function entry(PageTranslation $translation): IndexedPage
    {
        $page = $translation->page();

        $about = new PlaceholderPage($translation->title(), $translation->updatedAt());
        $fill = fn (?string $text): ?string => $text === null ? null : $this->details->fill($text, $translation->locale(), $about);

        return new IndexedPage(
            (int) $page->id(),
            $translation->locale(),
            $this->addresses->url($translation),
            $translation->title(),
            $fill($translation->seoTitle()),
            $translation->summary(),
            $fill($translation->description()),
            SiteVisibility::isOpenToEveryone($page->isPublic(), $this->settings),
            $translation->isNoindex(),
            $translation->canonicalUrl(),
            $page->depth(),
            $translation->updatedAt(),
            $this->texts->fill($translation->blocks(), $translation->locale()),
            $this->addresses->isHome($page),
        );
    }
}
