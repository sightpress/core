<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\Theme\ThemeLanguageSwitcher;

#[CoversClass(ThemeLanguageSwitcher::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SightPress\Core\Theme\EmptyCorePartials::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(TemplatePaths::class)]
final class ThemeLanguageSwitcherTest extends TestCase
{
    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testTheDefaultThemeShowsNoSwitcherOnASiteWithOneLanguage(): void
    {
        self::assertSame([], new ThemeLanguageSwitcher()->problems(TemplatePaths::defaultTheme()));
    }

    public function testASwitcherShownWhateverTheLanguagesIsReportedOnce(): void
    {
        $this->directory->write('templates/master.html.twig', <<<'TWIG'
            <html lang="{{ locale }}"><head>{% include '@seo/head.html.twig' %}<title>{{ t('Home') }}</title></head>
            <body><nav aria-label="{{ t('Languages') }}"><a href="/pt/" hreflang="pt" lang="pt">Português</a></nav>{{ title|user_date }}{% block content %}{% endblock %}</body></html>
            TWIG);
        $this->directory->write('templates/layouts/default.html.twig', "{% extends 'master.html.twig' %}");

        self::assertSame(
            ['templates/master.html.twig links to other languages (hreflang) on a site with one language: show the language switcher only when `languages` is not empty.'],
            new ThemeLanguageSwitcher()->problems($this->directory->path),
        );
    }

    public function testALayoutOfItsOwnIsCheckedToo(): void
    {
        $this->directory->write('templates/master.html.twig', '<html><body>{% block content %}{% endblock %}</body></html>');
        $this->directory->write('templates/layouts/home.html.twig', <<<'TWIG'
            {% extends 'master.html.twig' %}
            {% block content %}{% if site.multilingual %}<a href="/pt/" hreflang="pt">pt</a>{% endif %}<a href="/fr/" hreflang="fr">fr</a>{% endblock %}
            TWIG);
        $this->directory->write('templates/layouts/broken.html.twig', "{% extends 'missing.html.twig' %}");

        self::assertSame(
            ['templates/layouts/home.html.twig links to other languages (hreflang) on a site with one language: show the language switcher only when `languages` is not empty.'],
            new ThemeLanguageSwitcher()->problems($this->directory->path),
        );
    }

    public function testAFolderWithoutTemplatesHasNothingToCheck(): void
    {
        self::assertSame([], new ThemeLanguageSwitcher()->problems($this->directory->path));
    }
}
