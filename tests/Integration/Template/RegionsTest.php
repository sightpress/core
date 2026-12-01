<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Template;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * The admin panel in a region's wording (I-6), with the drafts shown as a reviewer sees them. Without
 * `admin.draft_languages` a region nobody has reviewed isn't offered, and its people get the language's own wording.
 */
#[CoversNothing]
final class RegionsTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function regions(): iterable
    {
        yield 'American English' => ['en-US', '/admin/appearance', ['The theme decides how the site looks: colors']];
        yield 'American English (organization)' => ['en-US', '/admin/settings', ['For an organization, its registered name', 'Mailing address']];
        yield 'Canadian English' => ['en-CA', '/admin/settings', ['For an organization, its registered name', 'Postal address']];
        yield 'Brazilian Portuguese' => ['pt-BR', '/admin/media', ['Enviar um arquivo']];
        yield 'Argentina' => ['es-AR', '/admin/media', ['Elegí Reanudar para continuar.']];
        yield 'Mexico reads Latin America' => ['es-MX', '/admin/nothing', ['verifica que es correcta']];
        yield 'a region without a file, by way of Latin America' => ['es-CO', '/admin/nothing', ['verifica que es correcta']];
    }

    /**
     * @param list<string> $texts
     */
    #[DataProvider('regions')]
    public function testTheScreensUseTheRegionsWording(string $locale, string $path, array $texts): void
    {
        $html = (string) $this->signedIn($locale, true)->request('GET', $path)->getBody();

        foreach ($texts as $text) {
            self::assertStringContainsString($text, html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
        }
    }

    public function testTheLanguagesAreGroupedAndEachIsInItsOwnLanguage(): void
    {
        $html = (string) $this->signedIn('pt-BR', true)->request('GET', '/admin')->getBody();

        self::assertStringContainsString('<optgroup label="Português" lang="pt">', $html);
        self::assertStringContainsString('<option value="pt-BR" lang="pt-BR" selected>Português (Brasil)</option>', $html);
        self::assertStringContainsString('<option value="es-419" lang="es-419">Español latinoamericano</option>', $html);
    }

    public function testDraftsAreNotOffered(): void
    {
        $browser = $this->signedIn('pt-BR', false);
        $html = (string) $browser->request('GET', '/admin')->getBody();

        self::assertStringContainsString('<option value="pt-PT" lang="pt-PT" selected>', $html);
        self::assertStringNotContainsString('value="pt-BR"', $html);
        self::assertStringNotContainsString('<optgroup', $html);
        self::assertStringContainsString('ficheiro', (string) $browser->request('GET', '/admin/media')->getBody());
    }

    private function signedIn(string $locale, bool $drafts): Browser
    {
        $this->site = new KernelSite('regions', tenant: ['admin' => ['default_locale' => 'en-GB', 'draft_languages' => $drafts]]);
        $container = $this->site->container();
        $now = new DateTimeImmutable();
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'Europe/London', $now, locale: $locale);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole('admin') ?? throw new \LogicException('admin'));
        $browser = new Browser($this->site->kernel, 'https://example.org');
        $browser->submit('/login', ['email' => 'ada@example.org', 'password' => self::PASSWORD]);

        return $browser;
    }
}
