<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Site;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Kernel;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Tenant\TenantConfigLoader;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Module\Console\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Maintenance mode through the whole kernel (H-4.2): every address of the site answers `503` with `Retry-After`,
 * `no-store` and `noindex`, without a cookie; a page kept by the page cache before isn't served meanwhile, and the
 * cache is clean after; a second app server sharing the database sees the flag at once. Runs on the DB matrix.
 */
#[CoversNothing]
final class MaintenanceTest extends TestCase
{
    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('maintenance');
        $editor = Services::get($this->site->container(), PageEditor::class);
        $now = new DateTimeImmutable();
        $editor->create('en-GB', new PageContent('Home', 'home', 'Welcome.', 'The home page.'))->changeState(PageState::Published, $now);
        $editor->create('en-GB', new PageContent('Opening hours', 'hours', 'When we open.', 'We open at ten.'))->changeState(PageState::Published, $now);
        Services::get($this->site->container(), PageRepository::class)->flush();
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testEveryAddressAnswersTheMaintenancePageOnEveryServerUntilItEnds(): void
    {
        $visitor = new Browser($this->site->kernel, 'https://example.org');
        self::assertStringContainsString('Opening hours', (string) $visitor->request('GET', '/hours')->getBody());
        self::assertStringContainsString('Opening hours', (string) $visitor->request('GET', '/hours')->getBody(), 'now kept by the page cache');

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:on', '--message' => 'Back by noon.']));
        $other = new Browser($this->otherServer(), 'https://example.org');
        foreach ([[$visitor, 'GET', '/hours'], [$visitor, 'GET', '/'], [$visitor, 'GET', '/robots.txt'], [$visitor, 'GET', '/admin'], [$visitor, 'POST', '/login'], [$other, 'GET', '/hours']] as [$browser, $method, $path]) {
            $response = $browser->request($method, $path);
            self::assertSame(503, $response->getStatusCode(), $method . ' ' . $path);
            self::assertSame('300', $response->getHeaderLine('Retry-After'), $path);
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), $path);
            self::assertSame('noindex', $response->getHeaderLine('X-Robots-Tag'), $path);
            self::assertFalse($response->hasHeader('Set-Cookie'), $path . ': no session starts');
            $body = (string) $response->getBody();
            self::assertStringContainsString('<h1>Demo is being updated</h1>', $body, $path);
            self::assertStringContainsString('<p>Back by noon.</p>', $body);
            self::assertStringContainsString('<meta name="robots" content="noindex">', $body);
            self::assertStringNotContainsString('Opening hours', $body, $path . ': the kept page isn\'t served');
        }
        $json = $visitor->request('GET', '/hours', headers: ['Accept' => 'application/json']);
        self::assertSame(503, $json->getStatusCode());
        self::assertStringContainsString('Demo is being updated', (string) $json->getBody());

        // A migration changes what a page shows, without the events that purge the page cache: once the site opens
        // again, nothing kept from before is served, on any server.
        Services::get($this->site->container(), Connection::class)->update('page_translations', ['title' => 'Opening times'], ['slug' => 'hours']);

        self::assertSame(Command::SUCCESS, $this->console(['command' => 'maintenance:off']));
        $response = new Browser($this->otherServer(), 'https://example.org')->request('GET', '/hours');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Opening times', (string) $response->getBody());
    }

    /**
     * Another app server: its own kernel on the same project and databases.
     */
    private function otherServer(): Kernel
    {
        return Kernel::fromConfig(
            new TenantConfigLoader()->load($this->site->project->path(), ['APP_ENV' => 'test', 'APP_SECRET' => SiteFixture::SECRET]),
            CoreModules::candidates(),
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(array $input): int
    {
        $application = $this->site->kernel->console();
        $application->setAutoExit(false);

        return new ApplicationTester($application)->run($input, ['interactive' => false]);
    }
}
