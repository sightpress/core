<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Contract;

use SightPress\Core\Page\Entity\PageRevision;
use SightPress\Core\Page\PageRepository;
use Psr\Clock\ClockInterface;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\Authorizer;
use SightPress\Core\Rbac\Contract\PageAction;

/**
 * Puts a proposed text in a page's history as a version of its own, without changing the page (GD-5). Someone who may
 * change the page can compare it and open it in the editor; nothing is published until they save it there.
 */
final readonly class ProposedText
{
    public function __construct(
        private PageRepository $pages,
        private Authorizer $authorizer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The languages the page is written in.
     *
     * @return list<string>
     */
    public function locales(int $pageId): array
    {
        return array_keys($this->pages->find($pageId)?->translations() ?? []);
    }

    public function mayPropose(Actor $actor, int $pageId): bool
    {
        $page = $this->pages->find($pageId);

        return $page !== null && $this->authorizer->can($actor, PageAction::Edit->value, $page);
    }

    /**
     * The text takes the place of the page's rich text; other blocks (a contact form, say) stay after it.
     *
     * @param array<string, string> $html locale => rich text; languages the page isn't written in are left out
     *
     * @return int|null the number of the version, or null when the page is gone or isn't written in any of them
     */
    public function propose(int $pageId, array $html, ?int $by): ?int
    {
        $page = $this->pages->find($pageId);
        if ($page === null) {
            return null;
        }
        $snapshot = $page->snapshot();
        $translations = $snapshot['translations'];
        $written = false;
        foreach ($html as $locale => $text) {
            if (!isset($translations[$locale])) {
                continue;
            }
            $others = array_values(array_filter($translations[$locale]['blocks'], static fn (array $block): bool => $block['type'] !== 'rich_text'));
            $translations[$locale]['blocks'] = [['type' => 'rich_text', 'version' => 1, 'data' => ['html' => $text]], ...$others];
            $written = true;
        }
        if (!$written) {
            return null;
        }
        $revision = new PageRevision($page, $this->pages->lastRevisionNumber($page) + 1, $by, $this->clock->now(), ['translations' => $translations, 'state' => 'draft'] + $snapshot);
        $this->pages->add($revision);
        $this->pages->flush();

        return $revision->number();
    }
}
