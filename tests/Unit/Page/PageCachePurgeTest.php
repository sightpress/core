<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\PageCachePurge;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Core\Tests\Support\RecordingPurger;
use SightPress\Module\Event\PageMoved;
use SightPress\Module\Event\PageSaved;
use SightPress\Module\Event\PageTransitioned;
use SightPress\Module\Event\RevisionRestored;

#[CoversClass(PageCachePurge::class)]
#[UsesNamespace('SightPress\Core')]
final class PageCachePurgeTest extends TestCase
{
    public function testANewTextForAPublishedPageDropsOnlyThatPageAndTheListsOfContent(): void
    {
        $fixture = new PageFixture();
        $page = $fixture->published('About');
        // The first save after publishing records the new state; the second changes only the page's own text.
        $fixture->editor()->save($page, 'en-GB', new PageContent('About', 'about'));
        $revision = $fixture->editor()->save($page, 'en-GB', new PageContent('About', 'about', null, 'New description.', [['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>New.</p>']]]));
        $purger = new RecordingPurger();

        new PageCachePurge($purger, $fixture->repository())(new PageSaved((int) $page->id(), 'en-GB', $revision->number(), null));

        self::assertSame([['page:' . $page->id(), 'pages:list'], 0], [$purger->tags, $purger->sites]);
    }

    public function testANewTitleSummaryOrAddressDropsTheWholeSite(): void
    {
        $fixture = new PageFixture();
        $page = $fixture->published('About');
        $purger = new RecordingPurger();
        $listener = new PageCachePurge($purger, $fixture->repository());

        foreach ([new PageContent('Our story', 'about'), new PageContent('Our story', 'story'), new PageContent('Our story', 'story', 'A summary.')] as $content) {
            $revision = $fixture->editor()->save($page, 'en-GB', $content);
            $listener(new PageSaved((int) $page->id(), 'en-GB', $revision->number(), null));
        }

        self::assertSame([[], 3], [$purger->tags, $purger->sites]);
    }

    public function testASavedDraftPurgesNothingAndAnythingUnclearPurgesTheSite(): void
    {
        $fixture = new PageFixture();
        $draft = $fixture->editor()->create('en-GB', new PageContent('Draft'));
        $fixture->repository()->flush();
        $first = $fixture->published('About');
        $untouched = new RecordingPurger();
        new PageCachePurge($untouched, $fixture->repository())(new PageSaved((int) $draft->id(), 'en-GB', 1, null));
        self::assertSame([[], 0], [$untouched->tags, $untouched->sites], 'visitors never saw a draft');
        $purger = new RecordingPurger();
        $listener = new PageCachePurge($purger, $fixture->repository());

        $listener(new PageSaved(9_999, 'en-GB', 1, null));
        $listener(new PageSaved((int) $first->id(), 'en-GB', 1, null));
        $listener(new RevisionRestored((int) $first->id(), 'en-GB', 1, 2, null));
        $listener(new PageTransitioned((int) $first->id(), 'publish', 'approved', 'published', null));
        $listener(new PageMoved((int) $first->id(), null, null, 2, 3, null));

        self::assertSame([[], 5], [$purger->tags, $purger->sites]);
        self::assertContains(PageSaved::class, PageCachePurge::EVENTS);
    }
}
