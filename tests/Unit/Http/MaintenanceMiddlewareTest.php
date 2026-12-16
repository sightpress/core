<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\Error\SiteInMaintenanceException;
use SightPress\Core\Http\MaintenanceMiddleware;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Site\Maintenance\SiteMaintenance;
use SightPress\Core\Tenant\SiteContext;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TestProject;

#[CoversClass(MaintenanceMiddleware::class)]
#[UsesNamespace('SightPress\Core')]
final class MaintenanceMiddlewareTest extends TestCase
{
    private TestProject $project;

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testASiteInMaintenanceGetsItsPageAndAnOpenOneGoesOn(): void
    {
        $maintenance = $this->maintenance('files');
        $middleware = new MaintenanceMiddleware($maintenance);
        $site = SiteFixture::site('demo', ['demo.example']);
        $handler = new CallbackHandler(static fn (): Response => new Response(200));
        $request = new ServerRequest('GET', 'https://demo.example/about');

        self::assertSame(200, $middleware->process($request, $handler)->getStatusCode(), 'no site, nothing to check');
        $request = $request->withAttribute(SiteContext::class, new SiteContext($site, new ArrayContainer()));
        self::assertSame(200, $middleware->process($request, $handler)->getStatusCode());

        $maintenance->on($site, 'Back by noon.');
        try {
            $middleware->process($request, $handler);
            self::fail('The site in maintenance answered.');
        } catch (SiteInMaintenanceException $exception) {
            self::assertSame($site->name, $exception->siteName);
            self::assertSame('Back by noon.', $exception->notice);
            self::assertSame($request, $exception->getRequest());
        }
    }

    public function testAFlagThatCantBeReadLetsTheRequestGoOn(): void
    {
        $middleware = new MaintenanceMiddleware($this->maintenance('database'));
        $request = new ServerRequest('GET', 'https://demo.example/')
            ->withAttribute(SiteContext::class, new SiteContext(SiteFixture::site('demo', ['demo.example']), new ArrayContainer()));

        self::assertSame(204, $middleware->process($request, new CallbackHandler(static fn (): Response => new Response(204)))->getStatusCode());
    }

    private function maintenance(string $store): SiteMaintenance
    {
        $this->project = new TestProject(['session' => ['store' => $store]]);

        return Services::get(Kernel::boot($this->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET])->container(), SiteMaintenance::class);
    }
}
