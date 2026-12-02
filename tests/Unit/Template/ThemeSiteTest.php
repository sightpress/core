<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Http\CurrentRequest;
use SightPress\Core\Template\ThemeSite;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContext;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\PageFixture;

#[CoversClass(ThemeSite::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Http')]
#[UsesNamespace('SightPress\Core\Infrastructure\Crypto')]
final class ThemeSiteTest extends TestCase
{
    public function testThemesSeeWhetherTheSiteBeingShownHasMoreThanOneLanguage(): void
    {
        $current = new CurrentRequest();
        $site = new ThemeSite($current);
        self::assertFalse($site->isMultilingual(), 'outside a request');

        $current->swap(new ServerRequest('GET', '/'));
        self::assertFalse($site->isMultilingual(), 'outside a site');

        $registered = PageFixture::site(['en-GB']);
        // The site as its admins last changed it wins over the registry's.
        $current->swap(new ServerRequest('GET', '/')->withAttribute(SiteContext::class, new SiteContext($registered, new ArrayContainer([Site::class => PageFixture::site(['en-GB', 'pt-PT'])]))));
        self::assertTrue($site->isMultilingual());

        $current->swap(new ServerRequest('GET', '/')->withAttribute(SiteContext::class, new SiteContext($registered, new ArrayContainer([]))));
        self::assertFalse($site->isMultilingual());
    }
}
