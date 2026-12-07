<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin;

use Psr\Container\ContainerInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\Admin\Document\DocumentAssembler;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\PageSaving;
use SightPress\Core\Page\Admin\Http\PageDocumentHandler;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Translations;
use SightPress\Core\Page\Admin\Editor\BlockFormView;
use SightPress\Core\Page\Admin\Editor\BlockOperation;
use SightPress\Core\Page\Admin\Editor\MediaChoices;
use SightPress\Core\Page\Admin\Editor\PageEditorScreen;
use SightPress\Core\Page\Admin\Http\NewPageHandler;
use SightPress\Core\Page\Admin\Http\PageEditorHandler;
use SightPress\Core\Page\Admin\Http\PageListHandler;
use SightPress\Core\Page\Admin\Http\PageOperationsHandler;
use SightPress\Core\Page\Admin\Http\PagePurgeHandler;
use SightPress\Core\Page\Admin\Http\PageRevisionHandler;
use SightPress\Core\Page\Admin\Http\PageRevisionsHandler;
use SightPress\Core\Page\Admin\Http\PageScheduleHandler;
use SightPress\Core\Page\Admin\Http\PageTranslationHandler;
use SightPress\Core\Page\Admin\Http\PageWorkflowHandler;
use SightPress\Core\Page\Admin\Http\RedirectsHandler;
use SightPress\Core\Page\Revision\RevisionDiff;
use SightPress\Core\Page\Revision\RevisionHistory;
use SightPress\Core\Rbac\Contract\AdminAccessMiddleware;
use SightPress\Module\Admin\AdminMenuItem;
use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\ModuleRequirement;
use SightPress\Module\Routing\Route;

/**
 * The page screens of the admin panel: the list of pages (a tree, with filters), starting a page, the page editor
 * with its block editor, search & AI fields, publish checks, workflow buttons (archive and trash too), copying and
 * moving the page, or writing it as one document in an optional editor ({@see PageEditors}); its older versions, compared word by word and restored as a new version; deleting a page in
 * the trash for good; and the redirects. Always on.
 */
final class PageAdminModule implements ModuleInterface
{
    public const string ID = 'page_admin';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            self::ID,
            '0.1.0',
            [
                new ModuleRequirement('site', '^0.1'),
                new ModuleRequirement('user', '^0.1'),
                new ModuleRequirement('rbac', '^0.1'),
                new ModuleRequirement('media', '^0.1'),
                new ModuleRequirement('block', '^0.1'),
                new ModuleRequirement('page', '^0.1'),
                new ModuleRequirement('admin', '^0.1'),
            ],
            required: true,
        );
    }

    public function register(ModuleRegistrar $registrar): void
    {
        $registrar->views()->add(self::ID, dirname(__DIR__, 3) . '/resources/views/page_admin');

        $services = $registrar->services();
        foreach ([
            PageAdmin::class, BlockData::class, BlockOperation::class, BlockFormView::class, MediaChoices::class,
            PageEditorScreen::class, PageListHandler::class, NewPageHandler::class, PageEditorHandler::class,
            PageWorkflowHandler::class, PageTranslationHandler::class, PageOperationsHandler::class, PagePurgeHandler::class,
            RedirectsHandler::class, RevisionHistory::class, RevisionDiff::class, PageRevisionsHandler::class,
            PageRevisionHandler::class, PageScheduleHandler::class, PageSaving::class, DocumentAssembler::class,
            PageDocumentHandler::class, PageRows::class,
        ] as $class) {
            $services->autowire($class);
        }
        $services->factory(PageEditors::class, static fn (ContainerInterface $container): PageEditors => new PageEditors(Services::get($container, SiteSettings::class), PageEditors::core(Services::get($container, BlockTypeCatalogue::class), Services::get($container, Translations::class))));
        foreach (PageEditors::settings() as $setting) {
            $registrar->settings()->add($setting);
        }

        $page = PageAdmin::PATH . '/{' . PageAdmin::ID_ATTRIBUTE . ':[0-9]+}';
        $routes = $registrar->routes();
        $routes->add(new Route('page_admin.list', PageAdmin::PATH, PageListHandler::class, middleware: [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.new', NewPageHandler::PATH, NewPageHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.edit', $page, PageEditorHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.document', $page . '/as/{' . PageDocumentHandler::EDITOR_ATTRIBUTE . ':[a-z]+}', PageDocumentHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.translations', $page . '/translations', PageTranslationHandler::class, ['POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.workflow', $page . '/workflow', PageWorkflowHandler::class, ['POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.operations', $page . '/operations', PageOperationsHandler::class, ['POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.delete', $page . '/delete', PagePurgeHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.revisions', $page . '/revisions', PageRevisionsHandler::class, middleware: [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.revision', $page . '/revisions/{' . PageRevisionHandler::NUMBER_ATTRIBUTE . ':[0-9]+}', PageRevisionHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.schedule', $page . '/schedule', PageScheduleHandler::class, ['POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('page_admin.redirects', RedirectsHandler::PATH, RedirectsHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $registrar->adminMenu()->add(new AdminMenuItem('page_admin.list', 'Pages', 'page_admin.list', 'page.edit.own', position: 10));
        $registrar->adminMenu()->add(new AdminMenuItem('page_admin.redirects', 'Redirects', 'page_admin.redirects', RedirectsHandler::PERMISSION, position: 15));
    }
}
