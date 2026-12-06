<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Page\Admin\Editor\BlockData;
use SightPress\Core\Page\Admin\Editor\BlockFormView;
use SightPress\Core\Page\Admin\Editor\BlockOperation;
use SightPress\Core\Page\Admin\Editor\MediaChoices;
use SightPress\Core\Page\Admin\Editor\PageEditorScreen;
use SightPress\Core\Page\Admin\Http\NewPageHandler;
use SightPress\Core\Page\Admin\Http\PageEditorHandler;
use SightPress\Core\Page\Admin\Http\PageListHandler;
use SightPress\Core\Page\Admin\Http\PageWorkflowHandler;
use SightPress\Core\Page\Admin\PageAdmin;
use SightPress\Core\Page\Admin\PageAdminModule;
use SightPress\Core\Rbac\Contract\AdminAccessMiddleware;

#[CoversClass(PageAdminModule::class)]
#[UsesNamespace('SightPress\Core')]
final class PageAdminModuleTest extends TestCase
{
    public function testIsRequiredAndRegistersThePageScreens(): void
    {
        $module = new PageAdminModule();
        $registry = ModuleRegistry::register(
            new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()),
        );

        self::assertSame('page_admin', $module->manifest()->id);
        self::assertTrue($module->manifest()->required);
        self::assertSame(['site', 'user', 'rbac', 'media', 'block', 'page', 'admin'], array_map(static fn ($r) => $r->moduleId, $module->manifest()->requires));
        foreach ([
            PageAdmin::class, BlockData::class, BlockOperation::class, BlockFormView::class, MediaChoices::class,
            PageEditorScreen::class, PageListHandler::class, NewPageHandler::class, PageEditorHandler::class, PageWorkflowHandler::class,
            \SightPress\Core\Page\Admin\Http\PageTranslationHandler::class, \SightPress\Core\Page\Admin\Http\PageOperationsHandler::class,
            \SightPress\Core\Page\Admin\Http\PagePurgeHandler::class, \SightPress\Core\Page\Admin\Http\RedirectsHandler::class,
            \SightPress\Core\Page\Revision\RevisionHistory::class, \SightPress\Core\Page\Revision\RevisionDiff::class,
            \SightPress\Core\Page\Admin\Http\PageRevisionsHandler::class, \SightPress\Core\Page\Admin\Http\PageRevisionHandler::class,
            \SightPress\Core\Page\Admin\Http\PageScheduleHandler::class, \SightPress\Core\Page\Admin\Editor\PageSaving::class,
            \SightPress\Core\Page\Admin\Document\DocumentAssembler::class, \SightPress\Core\Page\Admin\Http\PageDocumentHandler::class,
            \SightPress\Core\Page\Admin\Document\PageEditors::class,
        ] as $class) {
            self::assertArrayHasKey($class, $registry->services());
        }
        $factory = $registry->services()[\SightPress\Core\Page\Admin\Document\PageEditors::class]->item->factory;
        self::assertNotNull($factory);
        $editors = $factory(new \SightPress\Core\Tests\Support\ArrayContainer([\SightPress\Core\Site\Contract\SiteSettings::class => new \SightPress\Core\Tests\Support\ArraySiteSettings(), \SightPress\Core\Content\BlockTypeCatalogue::class => new \SightPress\Core\Content\BlockTypeCatalogue(), \SightPress\Core\Template\Translations::class => new \SightPress\Core\Template\Translations(new \Symfony\Component\Translation\Translator('en-GB'))]));
        self::assertInstanceOf(\SightPress\Core\Page\Admin\Document\PageEditors::class, $editors);
        self::assertSame(['html', 'markdown', 'text'], array_map(static fn ($editor): string => $editor->name, $editors->enabled()));
        $settings = array_values(array_filter($registry->settings(), static fn ($s) => $s->module === 'page_admin'));
        self::assertSame([['page.editor_html', 'Let people edit pages as HTML', true], ['page.editor_markdown', 'Let people edit pages as Markdown', true], ['page.editor_text', 'Let people edit pages as text only', true]], array_map(static fn ($s): array => [$s->item->key, $s->item->label, $s->item->default], $settings));
        $routes = [];
        foreach (array_filter($registry->routes(), static fn ($r) => $r->module === 'page_admin') as $route) {
            $routes[$route->item->name] = [$route->item->path, $route->item->handler, $route->item->methods, $route->item->middleware];
        }
        $admin = [AdminAccessMiddleware::class];
        self::assertSame([
            'page_admin.list' => ['/admin/pages', PageListHandler::class, ['GET'], $admin],
            'page_admin.new' => ['/admin/pages/new', NewPageHandler::class, ['GET', 'POST'], $admin],
            'page_admin.edit' => ['/admin/pages/{id:[0-9]+}', PageEditorHandler::class, ['GET', 'POST'], $admin],
            'page_admin.document' => ['/admin/pages/{id:[0-9]+}/as/{editor:[a-z]+}', \SightPress\Core\Page\Admin\Http\PageDocumentHandler::class, ['GET', 'POST'], $admin],
            'page_admin.translations' => ['/admin/pages/{id:[0-9]+}/translations', \SightPress\Core\Page\Admin\Http\PageTranslationHandler::class, ['POST'], $admin],
            'page_admin.workflow' => ['/admin/pages/{id:[0-9]+}/workflow', PageWorkflowHandler::class, ['POST'], $admin],
            'page_admin.operations' => ['/admin/pages/{id:[0-9]+}/operations', \SightPress\Core\Page\Admin\Http\PageOperationsHandler::class, ['POST'], $admin],
            'page_admin.delete' => ['/admin/pages/{id:[0-9]+}/delete', \SightPress\Core\Page\Admin\Http\PagePurgeHandler::class, ['GET', 'POST'], $admin],
            'page_admin.revisions' => ['/admin/pages/{id:[0-9]+}/revisions', \SightPress\Core\Page\Admin\Http\PageRevisionsHandler::class, ['GET'], $admin],
            'page_admin.revision' => ['/admin/pages/{id:[0-9]+}/revisions/{revision:[0-9]+}', \SightPress\Core\Page\Admin\Http\PageRevisionHandler::class, ['GET', 'POST'], $admin],
            'page_admin.schedule' => ['/admin/pages/{id:[0-9]+}/schedule', \SightPress\Core\Page\Admin\Http\PageScheduleHandler::class, ['POST'], $admin],
            'page_admin.redirects' => ['/admin/redirects', \SightPress\Core\Page\Admin\Http\RedirectsHandler::class, ['GET', 'POST'], $admin],
        ], $routes);
        $menu = array_values(array_filter($registry->adminMenu(), static fn ($m) => $m->module === 'page_admin'));
        self::assertSame(['page_admin.list', 'Pages', 'page.edit.own', 10], [$menu[0]->item->id, $menu[0]->item->label, $menu[0]->item->permission, $menu[0]->item->position]);
        self::assertSame(['page_admin.redirects', 'Redirects', 'page.edit.any', 15], [$menu[1]->item->id, $menu[1]->item->label, $menu[1]->item->permission, $menu[1]->item->position]);
        $views = array_values(array_filter($registry->views(), static fn ($v) => $v->module === 'page_admin'));
        self::assertFileExists($views[0]->item->directory . '/editor.html.twig');
    }
}
