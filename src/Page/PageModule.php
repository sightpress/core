<?php

declare(strict_types=1);

namespace SightPress\Core\Page;

use SightPress\Core\Page\Privacy\PageAuthorData;
use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\Contract\MarkdownPages;
use SightPress\Core\Page\Contract\PageTexts;
use SightPress\Core\Page\Contract\TranslationDrafts;
use SightPress\Core\Page\Contract\SearchablePages;
use SightPress\Core\Page\Contract\PageIndex;
use SightPress\Core\Page\Contract\ProposedText;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Page\Contract\MovedAddresses;
use SightPress\Core\Page\Contract\PageLinks;
use SightPress\Core\Page\Contract\PageOverview;
use SightPress\Core\Page\Contract\PageLayouts;
use SightPress\Core\Page\Contract\PublicPageRendering;
use SightPress\Core\Page\Http\PublicPageHandler;
use SightPress\Core\Page\Http\SectionAside;
use SightPress\Core\Page\Provisioning\DemoPages;
use SightPress\Core\Page\Provisioning\StarterPages;
use SightPress\Core\Page\Schedule\PageSchedule;
use SightPress\Core\Page\Schedule\ScheduledPages;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Core\Site\Contract\SiteProvisioning;
use SightPress\Module\Event\PageTransitioned;
use SightPress\Core\Page\Contract\PublicPages;
use SightPress\Core\Page\Publish\PublishChecker;
use SightPress\Core\Page\Workflow\PageWorkflow;
use SightPress\Core\Page\Workflow\ReviewRequestMailer;
use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\ModuleRequirement;
use SightPress\Module\Routing\Route;

/**
 * Pages: the `pages` tree, a translation per locale with its blocks, and a revision for every save. The
 * {@see PageEditor} creates, writes and moves pages; the {@see PageRepository} finds them; the {@see PageWorkflow}
 * moves them from draft to review to published (once the {@see PublishChecker} finds no errors), and asks editors
 * for a review by email; the {@see PublicPageHandler} serves the public site (`/` and `/{path}`); new sites get
 * the {@see StarterPages}. Always on. Its
 * permissions (`page.*`) are in core's catalogue, and the RBAC module's page voter decides who may do what.
 */
final class PageModule implements ModuleInterface
{
    public const string ID = 'page';

    public const string PATH_ATTRIBUTE = 'path';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            self::ID,
            '0.1.0',
            [
                new ModuleRequirement('site', '^0.1'),
                new ModuleRequirement('rbac', '^0.1'),
                new ModuleRequirement('block', '^0.1'),
                new ModuleRequirement('theme', '^0.1'),
                new ModuleRequirement('cache', '^0.1'),
            ],
            required: true,
        );
    }

    public function register(ModuleRegistrar $registrar): void
    {
        $registrar->migrations()->add(new PageMigrations());
        $registrar->services()->autowire(PageAuthorData::class);
        $registrar->privacy()->addProvider(PageAuthorData::class);

        $services = $registrar->services();
        $services->autowire(PageRepository::class, public: true);
        $services->autowire(PageAddresses::class, public: true);
        $services->autowire(PageLinkQuery::class, PageLinks::class, public: true);
        $services->autowire(PageListQuery::class);
        // A service of each site, because it reads the site's pages (block types that aren't services are built by the tenant).
        $services->autowire(PageListBlock::class);
        $services->autowire(PageIndexQuery::class, PageIndex::class, public: true);
        $services->autowire(PageMarkdown::class, MarkdownPages::class, public: true);
        $services->autowire(PageTextQuery::class, PageTexts::class, public: true);
        $services->autowire(TranslationDraftService::class, TranslationDrafts::class, public: true);
        $services->autowire(PublicPageHandler::class);
        $services->autowire(SectionAside::class);
        $services->autowire(PageLayoutQuery::class, PageLayouts::class, public: true);
        $services->autowire(PageRedirects::class, public: true);
        $services->autowire(RedirectedAddresses::class, MovedAddresses::class, public: true);
        $services->autowire(PageEditor::class, public: true);
        $services->autowire(StarterContent::class, public: true);
        $services->autowire(ProposedText::class, public: true);
        $services->autowire(PublishedPages::class, PublicPages::class, public: true);
        $services->autowire(PageOverviewQuery::class, PageOverview::class, public: true);
        $services->autowire(PublishChecker::class, public: true);
        $services->autowire(PageWorkflow::class, public: true);
        $services->autowire(ReviewRequestMailer::class);
        $services->autowire(StarterPages::class);
        $services->autowire(DemoPages::class);
        $services->autowire(PageSchedule::class, public: true);
        $services->autowire(ScheduledPages::class);
        $services->autowire(PageSearchDocuments::class);
        $services->factory(SearchablePages::class, static fn (ContainerInterface $container): SearchablePages => Services::get($container, PageSearchDocuments::class), public: true);
        $registrar->search()->addProvider(PageSearchDocuments::class);

        $registrar->views()->add(self::ID, dirname(__DIR__, 2) . '/resources/views/page');
        $registrar->blockTypes()->add(PageListBlock::class);
        $registrar->subscribers()->listen(PageTransitioned::class, ReviewRequestMailer::class);
        $registrar->subscribers()->listen(PublicPageRendering::class, SectionAside::class);
        $registrar->subscribers()->listen(SiteProvisioning::class, StarterPages::class, SiteProvisioning::CONTENT);
        $registrar->subscribers()->listen(SiteProvisioning::class, DemoPages::class, DemoPages::PRIORITY);
        $registrar->subscribers()->listen(ScheduleDue::class, ScheduledPages::class);
        // The page cache follows the pages (H-2.1).
        $registrar->services()->autowire(PageCachePurge::class);
        foreach (PageCachePurge::EVENTS as $event) {
            $registrar->subscribers()->listen($event, PageCachePurge::class);
        }

        $routes = $registrar->routes();
        $routes->add(new Route('page.home', '/', PublicPageHandler::class, ['GET', 'HEAD'], cacheable: true));
        $routes->add(new Route('page.show', '/{' . self::PATH_ATTRIBUTE . ':.+}', PublicPageHandler::class, ['GET', 'HEAD'], cacheable: true));
    }
}
