<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Admin\Http\PageListHandler;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Admin\PageRows;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Tests\Support\PageAdminFixture;
use SightPress\Core\User\Entity\User;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

#[CoversClass(PageListHandler::class)]
#[CoversClass(PageAdmin::class)]
#[UsesNamespace('SightPress\Core')]
final class PageListHandlerTest extends TestCase
{
    private PageAdminFixture $fixture;

    private User $editor;

    private User $contributor;

    protected function setUp(): void
    {
        $this->fixture = new PageAdminFixture();
        $this->editor = $this->fixture->admin->auth->user('bea@example.org', 'editor');
        $this->contributor = $this->fixture->admin->auth->user('cleo@example.org', 'contributor');
    }

    public function testOnlyPeopleWhoWritePagesMayUseIt(): void
    {
        $this->expectException(HttpForbiddenException::class);

        $this->list($this->fixture->admin->auth->user('max@example.org', 'member'));
    }

    public function testSaysWhenThereAreNoPages(): void
    {
        $html = $this->list($this->editor);

        self::assertStringContainsString('Pages at the top level (0)', $html);
        self::assertStringContainsString('<p>There are no pages yet.</p>', $html);
        self::assertStringContainsString('<a class="button" href="/admin/pages/new">Start a new page</a>', $html);
        self::assertStringNotContainsString('class="pagination"', $html);
    }

    public function testShowsOneLevelAtATimeWithItsStateAddressWriterAndThePagesUnderIt(): void
    {
        $editor = $this->fixture->pages->editor();
        $about = $this->fixture->pages->published('About');
        $this->fixture->pages->addresses()->setHome($about);
        $team = $editor->create('en-GB', new PageContent('Team'), $about, (int) $this->contributor->id());
        $editor->create('en-GB', new PageContent('Draft by Bea'), null, (int) $this->editor->id());

        $html = $this->list($this->editor);

        self::assertStringContainsString('Pages at the top level (2)', $html);
        self::assertMatchesRegularExpression('#<a href="/admin/pages/\d+" lang="en-GB" data-page-title>About</a>\s*<span class="page-list__meta">Published · Home page · <span class="page-list__url">/</span>#', $html);
        self::assertStringContainsString('<a href="/admin/pages?under=' . $about->id() . '">Pages under “About” (1)</a>', $html);
        self::assertStringNotContainsString('>Team</a>', $html, 'pages under others are one link away');
        self::assertStringContainsString('Written by you', $html);
        self::assertStringNotContainsString('nav class="breadcrumb"', $html);

        $under = $this->list($this->editor, [], '?under=' . $about->id());
        self::assertStringContainsString('<h2 id="page-tree-title">Pages under “About” (1)</h2>', $under);
        self::assertMatchesRegularExpression('#<nav class="breadcrumb" aria-label="Where you are in the site">\s*<ol>\s*<li><a href="/admin/pages">Top level</a></li>\s*<li><a href="/admin/pages\?under=\d+" aria-current="page">About</a></li>#', $under);
        self::assertStringContainsString('<a href="/admin/pages/' . $team->id() . '" lang="en-GB" data-page-title>Team</a>', $under);
        self::assertStringContainsString('<span class="page-list__url">/about/team</span>', $under);
        self::assertStringContainsString('Written by Ada', $under, 'the contributor fixture is named Ada');
        self::assertStringContainsString('<a class="button button--secondary" href="/admin/pages/new?under=' . $about->id() . '">Start a new page under “About”</a>', $under);
        self::assertStringContainsString('<a href="/admin/pages/' . $about->id() . '">Edit “About”</a>', $under);

        $deeper = $this->list($this->editor, [], '?under=' . $team->id());
        self::assertMatchesRegularExpression('#<li><a href="/admin/pages\?under=\d+">About</a></li>\s*<li><a href="/admin/pages\?under=\d+" aria-current="page">Team</a></li>#', $deeper);
        self::assertStringContainsString('<p>There are no pages under this page yet.</p>', $deeper);
    }

    public function testALongLevelComesAScreenfulAtATime(): void
    {
        $editor = $this->fixture->pages->editor();
        $events = $this->fixture->pages->published('Events');
        for ($n = 1; $n <= PageRows::PER_PAGE + 2; ++$n) {
            $editor->create('en-GB', new PageContent(sprintf('Event %02d', $n)), $events, (int) $this->editor->id());
        }

        $first = $this->list($this->editor, [], '?under=' . $events->id());
        self::assertStringContainsString('Pages under “Events” (52)', $first);
        self::assertStringContainsString('<p>Showing 1 to 50 of 52.</p>', $first);
        self::assertStringContainsString('>Event 50</a>', $first);
        self::assertStringNotContainsString('>Event 51</a>', $first);
        self::assertStringContainsString('<nav class="pagination" aria-label="Pages of the list">', $first);
        self::assertStringContainsString('href="/admin/pages?under=' . $events->id() . '&amp;page=2" rel="next"', $first);

        $last = $this->list($this->editor, [], '?under=' . $events->id() . '&page=9');
        self::assertStringContainsString('<p>Showing 51 to 52 of 52.</p>', $last);
        self::assertStringContainsString('>Event 52</a>', $last);
        self::assertStringNotContainsString('>Event 01</a>', $last);

        $found = $this->list($this->editor, [], '?q=event%25&sort=changed&page=x');
        self::assertStringContainsString('0 pages match', $found);
        $found = $this->list($this->editor, [], '?q=event&sort=changed&page=2');
        self::assertStringContainsString('53 pages match', $found, '"Events" itself matches too');
        self::assertStringContainsString('<p>Showing 51 to 53 of 53.</p>', $found);
        self::assertStringContainsString('href="/admin/pages?q=event&amp;sort=changed&amp;page=1" rel="prev"', $found);
        self::assertStringContainsString('<option value="changed" selected>Last changed, newest first</option>', $found);
    }

    public function testWritersSeeTheirOwnDraftsAndPublishedPagesOnly(): void
    {
        $editor = $this->fixture->pages->editor();
        $hidden = $editor->create('en-GB', new PageContent('Secret plans'), null, (int) $this->editor->id());
        $editor->create('en-GB', new PageContent('My notes'), $hidden, (int) $this->contributor->id());
        $other = $editor->create('en-GB', new PageContent('Other draft'), null, (int) $this->editor->id());

        $html = $this->list($this->contributor);

        self::assertStringContainsString('Pages at the top level (1)', $html);
        self::assertStringContainsString('<span class="page-list__hidden">A page you can’t open</span>', $html);
        self::assertStringContainsString('<a href="/admin/pages?under=' . $hidden->id() . '">Pages under a page you can’t open (1)</a>', $html);
        self::assertStringNotContainsString('Secret plans', $html);
        self::assertStringNotContainsString('Other draft', $html);
        self::assertStringNotContainsString('Start a new page</a>', $this->list($this->fixture->admin->auth->user('pub@example.org', null), ['page.publish']));

        $under = $this->list($this->contributor, [], '?under=' . $hidden->id());
        self::assertStringContainsString('My notes', $under);
        self::assertStringContainsString('<h2 id="page-tree-title">Pages under “a page you can’t open” (1)</h2>', $under);
        self::assertStringContainsString('aria-current="page">A page you can’t open</a>', $under);
        self::assertStringNotContainsString('Start a new page under', $under);
        self::assertStringNotContainsString('Secret plans', $under);

        $filtered = $this->list($this->contributor, [], '?mine=1');
        self::assertStringContainsString('1 page matches', $filtered);
        self::assertStringContainsString('Under: a page you can’t open', $filtered);

        foreach ([(int) $other->id(), 999] as $id) {
            try {
                $this->list($this->contributor, [], '?under=' . $id);
                self::fail('A page with nothing the person may open under it is not found.');
            } catch (HttpNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testFiltersByStateTextAndWriter(): void
    {
        $editor = $this->fixture->pages->editor();
        $about = $this->fixture->pages->published('About us');
        $editor->create('en-GB', new PageContent('Team'), $about, (int) $this->editor->id());
        $editor->create('en-GB', new PageContent('Opening hours'), null, (int) $this->contributor->id());

        $drafts = $this->list($this->editor, [], '?state=draft&q=TEAM');
        self::assertStringContainsString('1 page matches', $drafts);
        self::assertStringContainsString('Under: About us', $drafts);
        self::assertStringContainsString('<option value="draft" selected>Draft</option>', $drafts);
        self::assertStringContainsString('value="TEAM"', $drafts);
        self::assertStringContainsString('<a href="/admin/pages">Show all pages</a>', $drafts);
        self::assertStringNotContainsString('<p>Showing', $drafts);

        self::assertStringContainsString('0 pages match', $this->list($this->editor, [], '?state=published&mine=1'));
        self::assertStringContainsString('2 pages match', $this->list($this->editor, [], '?state=draft'));
        self::assertStringContainsString('Pages at the top level (2)', $this->list($this->editor, [], '?state=nonsense&under=x'));
    }

    public function testShowsMachineDraftedTranslationsAndPagesWithoutTheMainLanguage(): void
    {
        $this->fixture->pages->published('Home');
        $page = $this->fixture->pages->editor()->create('pt-PT', new PageContent('Só em português'), null, (int) $this->editor->id());

        $html = $this->list($this->editor);

        self::assertStringContainsString('<a href="/admin/pages/' . $page->id() . '" lang="pt-PT" data-page-title>Só em português</a>', $html);
        self::assertStringContainsString('<span class="page-list__url">/pt-pt/so-em-portugues</span>', $html);
    }

    public function testKnowsItsAddressesAndStates(): void
    {
        self::assertSame('/admin/pages/4', PageAdmin::editPath(4));
        self::assertSame('/admin/pages/4/workflow', PageAdmin::workflowPath(4));
        $labels = array_map(PageAdmin::stateLabel(...), \SightPress\Core\Rbac\Contract\PageState::cases());
        self::assertSame(['Draft', 'Waiting for review', 'Approved', 'Published', 'Archived', 'In the trash'], $labels);
    }

    /**
     * @param list<string> $permissions extra permissions for a person without a role
     */
    private function list(User $user, array $permissions = [], string $query = ''): string
    {
        $request = $this->fixture->admin->request($user, 'GET', '/admin/pages' . $query, [], $this->fixture->session);
        if ($permissions !== []) {
            $request = $request->withAttribute(\SightPress\Core\Rbac\Contract\Actor::class, new \SightPress\Core\Rbac\Contract\Actor((int) $user->id(), $permissions));
        }

        return (string) $this->fixture->listHandler()->handle($request)->getBody();
    }
}
