<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Workflow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Contract\PageTransition;
use SightPress\Module\Event\PageTransitioned;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\Workflow\PageMarkingStore;
use SightPress\Core\Page\Workflow\PageWorkflow;
use SightPress\Core\Page\Workflow\WorkflowException;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\PageVoter;
use SightPress\Core\Rbac\VoterAuthorizer;
use SightPress\Core\Page\Publish\PublishChecker;
use SightPress\Core\Page\Workflow\PublishBlocked;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Core\Theme\ThemeLoader;
use SightPress\Core\Theme\ThemePageColours;

#[CoversClass(PageWorkflow::class)]
#[CoversClass(PageMarkingStore::class)]
#[CoversClass(WorkflowException::class)]
#[CoversClass(PageTransition::class)]
#[CoversClass(PublishBlocked::class)]
#[UsesNamespace('SightPress\Core')]
final class PageWorkflowTest extends TestCase
{
    private const array CONTRIBUTOR = ['admin.access', 'page.create', 'page.edit.own', 'page.submit'];

    private const array EDITOR = ['admin.access', 'page.create', 'page.edit.own', 'page.edit.any', 'page.submit', 'page.publish'];

    private PageFixture $fixture;

    private PageWorkflow $workflow;

    protected function setUp(): void
    {
        $this->fixture = new PageFixture();
        $blocks = new BlockFixture([], $this->fixture->database);
        $checks = new PublishChecker(
            $blocks->validator(),
            $blocks->renderer(),
            $blocks->contexts($this->fixture->site),
            $blocks->media(),
            $this->fixture->repository(),
            new ThemePageColours(new ThemeLoader()->load(TemplatePaths::defaultTheme())),
            $this->fixture->site,
            $blocks->texts($this->fixture->site),
            $blocks->details(),
            $this->fixture->database->settings(),
        );
        $this->workflow = new PageWorkflow($this->fixture->repository(), new VoterAuthorizer([new PageVoter()]), $this->fixture->clock, $this->fixture, $checks);
    }

    public function testAContributorSubmitsAndAnEditorApprovesPublishesAndUnpublishes(): void
    {
        $contributor = new Actor(7, self::CONTRIBUTOR);
        $editor = new Actor(3, self::EDITOR);
        $page = $this->page(7);

        self::assertSame([PageTransition::Submit], $this->workflow->available($page, $contributor));
        $this->workflow->apply($page, PageTransition::Submit, $contributor);
        self::assertSame(PageState::InReview, $page->state());
        self::assertSame([], $this->workflow->available($page, $contributor), 'a contributor waits for the review');
        self::assertSame([PageTransition::Reject, PageTransition::Approve], $this->workflow->available($page, $editor));

        $this->workflow->apply($page, PageTransition::Approve, $editor, '  ');
        $this->workflow->apply($page, PageTransition::Publish, $editor);
        self::assertSame([PageTransition::Unpublish], $this->workflow->available($page, $editor));
        $this->workflow->apply($page, PageTransition::Unpublish, $editor, 'Out of date');

        $this->fixture->database->entityManager->clear();
        self::assertSame(PageState::Draft, $this->fixture->repository()->find((int) $page->id())?->state());
        $id = (int) $page->id();
        self::assertEquals(
            [
                new PageTransitioned($id, PageTransition::Submit->value, PageState::Draft->value, PageState::InReview->value, 7),
                new PageTransitioned($id, PageTransition::Approve->value, PageState::InReview->value, PageState::Approved->value, 3),
                new PageTransitioned($id, PageTransition::Publish->value, PageState::Approved->value, PageState::Published->value, 3),
                new PageTransitioned($id, PageTransition::Unpublish->value, PageState::Published->value, PageState::Draft->value, 3, 'Out of date'),
            ],
            array_values(array_filter($this->fixture->events, static fn (object $event): bool => $event instanceof PageTransitioned)),
        );
    }

    public function testAnEditorSendsAPageBackWithAComment(): void
    {
        $page = $this->page(7);
        $this->workflow->apply($page, PageTransition::Submit, new Actor(7, self::CONTRIBUTOR));

        $this->workflow->apply($page, PageTransition::Reject, new Actor(3, self::EDITOR), ' Add the opening times. ');

        self::assertSame(PageState::Draft, $page->state());
        $last = end($this->fixture->events);
        self::assertInstanceOf(PageTransitioned::class, $last);
        self::assertSame('Add the opening times.', $last->comment);
    }

    public function testPublishingNeedsThePublishChecksToFindNoErrors(): void
    {
        $editor = new Actor(3, self::EDITOR);
        $page = $this->fixture->editor()->create('en-GB', new PageContent('Gallery', null, null, null, [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Deep', 'level' => 4]],
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Deeper', 'level' => 6]],
        ]), null, 3);
        $this->workflow->apply($page, PageTransition::Submit, $editor);
        $this->workflow->apply($page, PageTransition::Approve, $editor);

        try {
            $this->workflow->apply($page, PageTransition::Publish, $editor);
            self::fail('Expected publishing to be blocked.');
        } catch (PublishBlocked $blocked) {
            self::assertSame('2 problems stop this page being published. Fix them and publish again.', $blocked->getMessage());
            self::assertCount(2, $blocked->report->errors());
        }
        self::assertSame(PageState::Approved, $page->state());

        $this->fixture->editor()->save($page, 'en-GB', new PageContent('Gallery', null, null, null, [['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Deep', 'level' => 4]]]));
        try {
            $this->workflow->apply($page, PageTransition::Publish, $editor);
            self::fail('Expected publishing to be blocked.');
        } catch (PublishBlocked $blocked) {
            self::assertSame('1 problem stops this page being published. Fix it and publish again.', $blocked->getMessage());
        }

        $this->fixture->editor()->save($page, 'en-GB', new PageContent('Gallery'));
        $this->workflow->apply($page, PageTransition::Publish, $editor);
        self::assertSame(PageState::Published, $page->state(), 'warnings don\'t stop publishing');
    }

    public function testRefusesStepsThatDontStartFromThePagesState(): void
    {
        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage('"Publish" can\'t be done now: the page is a draft.');

        $this->workflow->apply($this->page(7), PageTransition::Publish, new Actor(3, self::EDITOR));
    }

    public function testRefusesPeopleWhoMayNotTakeTheStep(): void
    {
        $page = $this->page(7);
        $this->workflow->apply($page, PageTransition::Submit, new Actor(7, self::CONTRIBUTOR));

        try {
            $this->workflow->apply($page, PageTransition::Approve, new Actor(7, self::CONTRIBUTOR));
            self::fail('Expected the step to be refused.');
        } catch (WorkflowException $exception) {
            self::assertTrue($exception->forbidden);
            self::assertSame('You don\'t have permission to do "Approve" on this page.', $exception->getMessage());
        }
        self::assertFalse($this->workflow->can($this->page(8), PageTransition::Submit, new Actor(7, self::CONTRIBUTOR)), 'not their page');
        self::assertFalse($this->workflow->can($page, PageTransition::Approve, Actor::anonymous()));
        self::assertSame(PageState::InReview, $page->state());
    }

    public function testLimitsTheComment(): void
    {
        $page = $this->page(7);

        try {
            $this->workflow->apply($page, PageTransition::Submit, new Actor(7, self::CONTRIBUTOR), str_repeat('a', 1001));
            self::fail('Expected the comment to be refused.');
        } catch (WorkflowException $exception) {
            self::assertFalse($exception->forbidden);
            self::assertSame('Keep the comment to 1000 characters or fewer.', $exception->getMessage());
        }
        self::assertSame(PageState::Draft, $page->state());
    }

    /**
     * @return iterable<string, array{PageState, list<string>}>
     */
    public static function states(): iterable
    {
        yield 'in review' => [PageState::InReview, ['waiting for review']];
        yield 'approved' => [PageState::Approved, ['approved']];
        yield 'published' => [PageState::Published, ['published']];
        yield 'archived' => [PageState::Archived, ['archived']];
        yield 'trash' => [PageState::Trash, ['in the trash']];
    }

    /**
     * @param list<string> $words
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('states')]
    public function testNamesThePagesStateWhenAStepCantBeTaken(PageState $state, array $words): void
    {
        $page = $this->page(7);
        $page->changeState($state, $this->fixture->clock->now());

        $this->expectExceptionMessage('"Submit for review" can\'t be done now: the page is ' . $words[0] . '.');

        $this->workflow->apply($page, PageTransition::Submit, new Actor(3, self::EDITOR));
    }

    public function testArchivesRestoresTrashesAndUntrashesKeepingTheTreeWhole(): void
    {
        $editor = new Actor(3, [...self::EDITOR, 'page.archive', 'page.delete']);
        $about = $this->fixture->published('About');
        $team = $this->fixture->published('Team', [], $about);

        self::assertSame([PageTransition::Unpublish, PageTransition::Archive, PageTransition::Trash], $this->workflow->available($about, $editor));
        $this->workflow->apply($about, PageTransition::Archive, $editor);
        self::assertSame(PageState::Archived, $about->state());
        self::assertSame([PageTransition::Restore, PageTransition::Trash], $this->workflow->available($about, $editor));

        try {
            $this->workflow->apply($about, PageTransition::Trash, $editor);
            self::fail('A page with live pages under it stays out of the trash.');
        } catch (WorkflowException $exception) {
            self::assertSame('This page has pages under it. Move them somewhere else or put them in the trash first.', $exception->getMessage());
        }
        $this->workflow->apply($team, PageTransition::Trash, $editor);
        $this->workflow->apply($about, PageTransition::Trash, $editor);
        self::assertSame([PageState::Trash, PageState::Trash], [$about->state(), $team->state()]);
        self::assertSame([PageTransition::Untrash], $this->workflow->available($team, $editor));

        try {
            $this->workflow->apply($team, PageTransition::Untrash, $editor);
            self::fail('A page under a page in the trash stays there.');
        } catch (WorkflowException $exception) {
            self::assertSame('The page above this one is in the trash. Take that page out of the trash first.', $exception->getMessage());
        }
        $this->workflow->apply($about, PageTransition::Untrash, $editor);
        $this->workflow->apply($team, PageTransition::Untrash, $editor);
        self::assertSame([PageState::Draft, PageState::Draft], [$about->state(), $team->state()]);
        $this->workflow->apply($about, PageTransition::Archive, $editor);
        $this->workflow->apply($about, PageTransition::Restore, $editor);
        self::assertSame(PageState::Draft, $about->state());

        $steps = array_map(static fn (object $event): string => $event instanceof PageTransitioned ? $event->transition . ':' . $event->from . '>' . $event->to : '', $this->fixture->events);
        self::assertSame(['archive:published>archived', 'trash:published>trash', 'trash:archived>trash', 'untrash:trash>draft', 'untrash:trash>draft', 'archive:draft>archived', 'restore:archived>draft'], array_values(array_filter($steps, static fn (string $step): bool => $step !== '')));
    }

    public function testDescribesEachStep(): void
    {
        self::assertSame(
            [
                ['submit', ['draft'], 'in_review', 'page.submit', 'Submit for review', false],
                ['reject', ['in_review'], 'draft', 'page.reject', 'Send back to draft', true],
                ['approve', ['in_review'], 'approved', 'page.approve', 'Approve', false],
                ['publish', ['approved'], 'published', 'page.publish', 'Publish', false],
                ['unpublish', ['published'], 'draft', 'page.unpublish', 'Unpublish', true],
                ['archive', ['draft', 'in_review', 'approved', 'published'], 'archived', 'page.archive', 'Archive', true],
                ['restore', ['archived'], 'draft', 'page.restore', 'Restore as a draft', false],
                ['trash', ['draft', 'in_review', 'approved', 'published', 'archived'], 'trash', 'page.trash', 'Put in the trash', true],
                ['untrash', ['trash'], 'draft', 'page.untrash', 'Take out of the trash', false],
            ],
            array_map(static fn (PageTransition $t): array => [$t->value, array_map(static fn ($state): string => $state->value, $t->fromStates()), $t->toState()->value, $t->action()->value, $t->label(), $t->isBackwards()], PageTransition::cases()),
        );
    }

    public function testTheMarkingStoreOnlyHandlesPagesChangedAtAGivenTime(): void
    {
        $store = new PageMarkingStore();
        $page = $this->page(7);

        self::assertSame(['draft' => 1], $store->getMarking($page)->getPlaces());
        foreach ([
            static fn () => $store->getMarking(new \stdClass()),
            static fn () => $store->setMarking($page, new \Symfony\Component\Workflow\Marking(['approved' => 1])),
            fn () => $store->setMarking($page, new \Symfony\Component\Workflow\Marking(['approved' => 1, 'draft' => 1]), ['now' => $this->fixture->clock->now()]),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a LogicException.');
            } catch (\LogicException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertSame(PageState::Draft, $page->state());
    }

    private function page(int $author): Page
    {
        return $this->fixture->editor()->create('en-GB', new PageContent('Page ' . bin2hex(random_bytes(3))), null, $author);
    }

    public function testItsMessagesCanBeShownTranslated(): void
    {
        $exception = new WorkflowException(new \SightPress\Core\Template\Message('“{label}” can’t be done now.', ['label' => 'Publish']), true);

        self::assertSame('“Publish” can’t be done now.', $exception->getMessage());
        self::assertSame('“{label}” can’t be done now.', $exception->text()->text);
        self::assertTrue($exception->forbidden);
    }
}
