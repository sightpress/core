<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Page\Admin\Http\NewPageHandler;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tests\Support\PageAdminFixture;
use SightPress\Core\User\Entity\User;
use Slim\Exception\HttpForbiddenException;

#[CoversClass(NewPageHandler::class)]
#[CoversClass(PageAdmin::class)]
#[UsesNamespace('SightPress\Core')]
final class NewPageHandlerTest extends TestCase
{
    private PageAdminFixture $fixture;

    private User $contributor;

    protected function setUp(): void
    {
        $this->fixture = new PageAdminFixture();
        $this->contributor = $this->fixture->admin->auth->user('cleo@example.org', 'contributor');
    }

    public function testOnlyPeopleWhoCreatePagesMayStartOne(): void
    {
        $this->expectException(HttpForbiddenException::class);

        $this->fixture->handle($this->fixture->newHandler(), $this->fixture->admin->auth->user('max@example.org', 'member'), 'GET', NewPageHandler::PATH);
    }

    public function testAsksForTheTitlePlaceAndLayout(): void
    {
        $about = $this->fixture->pages->published('About');
        $deep = $about;
        for ($depth = 1; $depth < Page::MAX_DEPTH; ++$depth) {
            $deep = $this->fixture->pages->editor()->create('en-GB', new PageContent('Level ' . $depth), $deep);
        }

        $html = (string) $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'GET', NewPageHandler::PATH)->getBody();

        self::assertStringContainsString('<h1>Start a new page</h1>', $html);
        self::assertStringContainsString('<form class="admin-filters" action="/admin/pages/new" method="get" role="search" aria-labelledby="parent-search-title">', $html);
        self::assertStringContainsString('<option value="top" selected>None: a top-level page</option>', $html);
        self::assertStringContainsString('>About (/)</option>', $html, 'the first page is the home page');
        self::assertStringNotContainsString('Level 1', $html, 'only the top level until a page is searched for');
        self::assertStringContainsString('Only the pages at the top level are listed here', $html);
        self::assertStringContainsString('Home page: the title and summary as a large introduction', $html);

        $editor = $this->fixture->admin->auth->user('bea@example.org', 'editor');
        self::assertStringNotContainsString('Level 1 (', (string) $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'GET', NewPageHandler::PATH . '?parent_q=level')->getBody(), 'only pages the person may see');
        $found = (string) $this->fixture->handle($this->fixture->newHandler(), $editor, 'GET', NewPageHandler::PATH . '?parent_q=level')->getBody();
        self::assertStringContainsString('>Level 1 (/about/level-1)</option>', $found);
        self::assertStringNotContainsString('Level 9 (', $found, 'nothing can go under the deepest page');
        self::assertStringNotContainsString('>About (/about)</option>', $found);
        self::assertStringContainsString('The pages with “level” in their title, up to 20.', $found);
        self::assertStringContainsString('value="level"', $found);
        self::assertStringContainsString('No page has “zebra” in its title.', (string) $this->fixture->handle($this->fixture->newHandler(), $editor, 'GET', NewPageHandler::PATH . '?parent_q=zebra')->getBody());

        $under = (string) $this->fixture->handle($this->fixture->newHandler(), $editor, 'GET', NewPageHandler::PATH . '?under=' . $deep->parent()?->id())->getBody();
        self::assertStringContainsString('<option value="page-' . $deep->parent()?->id() . '" selected>Level 8 (', $under, 'the page list\'s "Start a new page under …"');
        self::assertStringContainsString('<option value="top" selected>None: a top-level page</option>', (string) $this->fixture->handle($this->fixture->newHandler(), $editor, 'GET', NewPageHandler::PATH . '?under=' . $deep->id())->getBody(), 'nothing can go under the deepest page, so the top level is chosen');
    }

    public function testStartsADraftAndOpensItInTheEditor(): void
    {
        $about = $this->fixture->pages->published('About');

        $deep = $this->fixture->pages->published('Deep', [], $this->fixture->pages->published('Section'));

        $response = $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'POST', NewPageHandler::PATH, ['title' => 'Our team', 'parent' => 'page-' . $about->id(), 'layout' => 'home']);

        self::assertSame(303, $response->getStatusCode());
        $page = $this->fixture->pages->repository()->findByPath('en-GB', 'about/our-team')?->page();
        self::assertNotNull($page);
        self::assertSame(PageAdmin::editPath((int) $page->id()), $response->getHeaderLine('Location'));
        self::assertSame(['home', PageState::Draft, (int) $this->contributor->id()], [$page->layout(), $page->state(), $page->authorId()]);
        self::assertSame(['“Our team” has been started as a draft. Add its content, then save it.'], array_map(strval(...), Flash::take($this->fixture->session)));

        $top = $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'POST', NewPageHandler::PATH, ['title' => 'Events', 'parent' => 'top', 'layout' => 'default']);
        self::assertSame(303, $top->getStatusCode());
        self::assertSame('default', $this->fixture->pages->repository()->findByPath('en-GB', 'events')?->page()->layout());

        $under = $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'POST', NewPageHandler::PATH, ['title' => 'Deeper', 'parent' => 'page-' . $deep->id(), 'layout' => 'default']);
        self::assertSame(303, $under->getStatusCode(), 'a page found by its title, not among the top-level ones');
        self::assertNotNull($this->fixture->pages->repository()->findByPath('en-GB', 'section/deep/deeper'));
        $unknown = $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'POST', NewPageHandler::PATH, ['title' => 'Lost', 'parent' => 'page-999', 'layout' => 'default']);
        self::assertSame(422, $unknown->getStatusCode());
    }

    public function testExplainsWhatIsWrong(): void
    {
        $missing = $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'POST', NewPageHandler::PATH, ['title' => '', 'parent' => 'top', 'layout' => 'default']);
        self::assertSame(422, $missing->getStatusCode());
        self::assertStringContainsString('1 error:', (string) $missing->getBody());

        $reserved = $this->fixture->handle($this->fixture->newHandler(), $this->contributor, 'POST', NewPageHandler::PATH, ['title' => 'Admin', 'parent' => 'top', 'layout' => 'default']);
        self::assertSame(422, $reserved->getStatusCode());
        self::assertStringContainsString('The address &quot;admin&quot; is used by the system.', (string) $reserved->getBody());
    }
}
