<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Admin\PageFilter;
use SightPress\Core\Page\Admin\PageRow;
use SightPress\Core\Page\Admin\PageRows;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tests\Support\PageAdminFixture;

#[CoversClass(PageRows::class)]
#[CoversClass(PageRow::class)]
#[CoversClass(PageFilter::class)]
#[UsesNamespace('SightPress\Core')]
final class PageRowsTest extends TestCase
{
    private PageAdminFixture $fixture;

    private PageRows $rows;

    protected function setUp(): void
    {
        $this->fixture = new PageAdminFixture();
        $this->rows = $this->fixture->rows();
    }

    public function testReadsALevelOfTheTreeAPageAtATimeWithoutBlocks(): void
    {
        $editor = $this->fixture->pages->editor();
        $about = $this->fixture->pages->published('About');
        $team = $editor->create('en-GB', new PageContent('Team'), $about, 7);
        $this->fixture->pages->translated($about, 'pt-PT', new PageContent('About'));
        $this->fixture->pages->translated($team, 'pt-PT', new PageContent('Equipa'));
        $editor->create('en-GB', new PageContent('History'), $about, 8);
        $editor->create('en-GB', new PageContent('Contact'), null, 7);
        $all = new Actor(1, ['page.edit.any']);

        self::assertSame(['About', 'Contact'], array_map(static fn (PageRow $row): ?string => $row->title('en-GB'), $this->rows->level($all, null, 0)));
        self::assertSame(['Contact'], array_map(static fn (PageRow $row): ?string => $row->title('en-GB'), $this->rows->level($all, null, 1, 5)));
        self::assertSame(2, $this->rows->countLevel($all, (int) $about->id()));
        self::assertSame([(int) $about->id() => 2], $this->rows->childCounts($all, [(int) $about->id(), (int) $team->id()]));
        self::assertSame([], $this->rows->childCounts($all, []));

        [$row] = $this->rows->level($all, (int) $about->id(), 0, 1);
        self::assertSame([(int) $team->id(), (int) $about->id(), $team->treePath(), 1, PageState::Draft, true, 7], [$row->id, $row->parentId, $row->treePath, $row->depth, $row->state(), $row->isPublic(), $row->authorId()]);
        self::assertSame(['en-GB', 'pt-PT'], array_keys($row->translations));
        self::assertSame(['title' => 'Equipa', 'path' => 'about/equipa', 'machine' => false], $row->translations['pt-PT']);
        self::assertSame([(int) $about->id()], $row->ancestorIds());
        self::assertEquals($team->updatedAt(), $row->updatedAt);
        self::assertNull($row->publishAt);
        self::assertSame('pt-PT', $row->shownLocale('pt-PT'));
        self::assertSame('en-GB', $row->shownLocale('de-DE'), 'without the main language, the first translation');
        self::assertSame('Team', $row->title('de-DE'));
        self::assertSame([3, 12], PageRow::above('/3/12/40/', 40));
    }

    public function testAPageWithoutTranslationsHasNoTitle(): void
    {
        $row = new PageRow(4, null, '/4/', 0, PageState::Draft, true, null, new DateTimeImmutable(), null, null, []);

        self::assertNull($row->shownLocale('en-GB'));
        self::assertNull($row->title('en-GB'));
        self::assertSame([], $row->ancestorIds());
    }

    public function testWritersSeeTheirOwnPagesAndTheWayDownToThem(): void
    {
        $editor = $this->fixture->pages->editor();
        $secret = $editor->create('en-GB', new PageContent('Secret plans'), null, 8);
        $mine = $editor->create('en-GB', new PageContent('My notes'), $secret, 7);
        $editor->create('en-GB', new PageContent('Other draft'), null, 8);
        $members = $this->fixture->pages->published('Members news');
        $members->setPublic(false, new DateTimeImmutable());
        $this->fixture->pages->repository()->flush();
        $writer = new Actor(7, ['page.edit.own']);

        self::assertSame([(int) $secret->id(), (int) $members->id()], array_map(static fn (PageRow $row): int => $row->id, $this->rows->level($writer, null, 0)));
        self::assertSame([(int) $secret->id() => 1], $this->rows->childCounts($writer, [(int) $secret->id()]));
        self::assertSame(1, $this->rows->countLevel($writer, (int) $secret->id()));
        self::assertSame([(int) $mine->id()], array_map(static fn (PageRow $row): int => $row->id, $this->rows->matching($writer, new PageFilter(mine: true), 0)));
        self::assertSame(0, $this->rows->countMatching(new Actor(9, ['page.edit.own']), new PageFilter(mine: true)));
        self::assertSame(0, $this->rows->countLevel(Actor::anonymous(), null), 'signed out, members-only pages are hidden');
        self::assertSame(1, $this->rows->countLevel(new Actor(5, ['page.publish']), null), 'signed in, published pages for members are seen');
    }

    public function testFindsPagesByStateAndTitleInAnyLanguageSortedByTitleOrLastChange(): void
    {
        $editor = $this->fixture->pages->editor();
        $zoo = $editor->create('en-GB', new PageContent('Zoo visits'), null, 7);
        $this->fixture->pages->clock->advance(3600);
        $art = $editor->create('en-GB', new PageContent('Art 100% fun'), null, 7);
        $this->fixture->pages->translated($art, 'pt-PT', new PageContent('Arte para todos'));
        $all = new Actor(1, ['page.edit.any']);

        $ids = self::ids(...);
        self::assertSame([(int) $art->id(), (int) $zoo->id()], $ids($this->rows->matching($all, new PageFilter(PageState::Draft), 0)));
        self::assertSame([(int) $art->id()], $ids($this->rows->matching($all, new PageFilter(text: 'ARTE PARA'), 0)));
        self::assertSame([(int) $art->id()], $ids($this->rows->matching($all, new PageFilter(text: '100%'), 0)), 'a % is text, not a wildcard');
        self::assertSame([], $ids($this->rows->matching($all, new PageFilter(text: '_oo%'), 0)));
        self::assertSame([(int) $art->id(), (int) $zoo->id()], $ids($this->rows->matching($all, new PageFilter(PageState::Draft, sort: PageRows::BY_CHANGE), 0)));
        self::assertSame(1, $this->rows->countMatching($all, new PageFilter(text: 'zoo')));
        self::assertSame([], $this->rows->rows([]));
        self::assertSame([(int) $zoo->id()], array_keys($this->rows->rows([(int) $zoo->id(), (int) $zoo->id()])));
    }

    public function testOffersPlacesToPutAPageThatDontGrowWithTheSite(): void
    {
        $editor = $this->fixture->pages->editor();
        $about = $this->fixture->pages->published('About');
        $team = $editor->create('en-GB', new PageContent('Team'), $about);
        $editor->create('en-GB', new PageContent('Team photos'), $team);
        $trashed = $editor->create('en-GB', new PageContent('Old team'));
        $trashed->changeState(PageState::Trash, new DateTimeImmutable());
        $this->fixture->pages->repository()->flush();
        $all = new Actor(1, ['page.edit.any']);
        $titles = self::titles(...);

        self::assertSame(['About'], $titles($this->rows->parentChoices($all, '')), 'without text, the top level (not the trash)');
        self::assertSame(['Team', 'Team photos'], $titles($this->rows->parentChoices($all, ' team ')));
        self::assertSame(['Team'], $titles($this->rows->parentChoices($all, 'team', null, 1)));
        self::assertSame([], $titles($this->rows->parentChoices($all, 'team', $team)), 'never itself or a page under it');
        self::assertSame([], $titles($this->rows->parentChoices(new Actor(9, ['page.edit.own']), 'team')), 'only pages the person may see');
        self::assertSame('Team', $this->rows->parentChoice($all, (int) $team->id())?->title('en-GB'));
        self::assertNull($this->rows->parentChoice($all, (int) $team->id(), $about));
        self::assertNull($this->rows->parentChoice($all, (int) $trashed->id()));
    }

    public function testTheFiltersComeFromTheQueryAndGoBackIntoLinks(): void
    {
        $filter = PageFilter::fromQuery(['state' => 'draft', 'q' => ' 50% off ', 'mine' => '1', 'sort' => 'changed']);

        self::assertSame([PageState::Draft, '50% off', true, PageRows::BY_CHANGE, true], [$filter->state, $filter->text, $filter->mine, $filter->sort, $filter->isSet()]);
        self::assertSame('q=50%25%20off&state=draft&mine=1&sort=changed', $filter->query());
        $none = PageFilter::fromQuery(['state' => 'nonsense', 'q' => ['x'], 'mine' => 'yes', 'sort' => 'size']);
        self::assertSame([null, '', false, PageRows::BY_TITLE, false, ''], [$none->state, $none->text, $none->mine, $none->sort, $none->isSet(), $none->query()]);
    }

    /**
     * @param list<PageRow> $rows
     *
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (PageRow $row): int => $row->id, $rows);
    }

    /**
     * @param list<PageRow> $rows
     *
     * @return list<?string>
     */
    private static function titles(array $rows): array
    {
        return array_map(static fn (PageRow $row): ?string => $row->title('en-GB'), $rows);
    }
}
