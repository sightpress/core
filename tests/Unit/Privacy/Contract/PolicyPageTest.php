<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Privacy\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Contract\PageLink;
use SightPress\Core\Page\Contract\PageLinks;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Privacy\Contract\PolicyPage;
use SightPress\Core\Tests\Support\ArraySiteSettings;
use SightPress\Core\Tests\Support\PageFixture;

#[CoversClass(PolicyPage::class)]
#[UsesNamespace('SightPress\Core')]
final class PolicyPageTest extends TestCase
{
    public function testIsTheChosenPageOrTheOneTheSiteWasMadeWith(): void
    {
        $settings = new ArraySiteSettings();
        $policy = new PolicyPage($settings, $this->links([]), new PageFixture()->site);
        self::assertNull($policy->id());
        self::assertNull($policy->url('en-GB', true));

        foreach (['', 'nonsense', '{"pages":[]}', '{"pages":{"privacy":"4"}}'] as $broken) {
            $settings->set(StarterContent::SETTING, $broken);
            self::assertNull($policy->id(), $broken);
        }
        $settings->set(StarterContent::SETTING, '{"pages":{"privacy":4}}');
        self::assertSame(4, $policy->id());

        $settings->set(PolicyPage::SETTING, '9');
        self::assertSame(9, $policy->id());
        $settings->set(PolicyPage::SETTING, 'x');
        self::assertSame(4, $policy->id());
    }

    public function testLinksToAPageTheReaderCanOpen(): void
    {
        $settings = new ArraySiteSettings();
        $settings->set(PolicyPage::SETTING, '9');
        $site = new PageFixture()->site;
        $link = static fn (string $url, bool $public, bool $published): PageLink => new PageLink(9, 'Privacy', $url, 0, $public, published: $published);

        $policy = new PolicyPage($settings, $this->links(['pt-PT' => $link('/pt-pt/privacidade', true, true), $site->defaultLocale => $link('/privacy', true, true)]), $site);
        self::assertSame('/pt-pt/privacidade', $policy->url('pt-PT', false));
        self::assertSame('/privacy', $policy->url('es', false), 'the main language when it isn’t written in theirs');

        $policy = new PolicyPage($settings, $this->links([$site->defaultLocale => $link('/privacy', false, true)]), $site);
        self::assertNull($policy->url($site->defaultLocale, false), 'members only');
        self::assertSame('/privacy', $policy->url($site->defaultLocale, true));

        $policy = new PolicyPage($settings, $this->links([$site->defaultLocale => $link('/privacy', false, false)]), $site);
        self::assertNull($policy->url($site->defaultLocale, true), 'not published');
    }

    /**
     * @param array<string, PageLink> $links locale => link to page 9
     */
    private function links(array $links): PageLinks
    {
        return new readonly class ($links) implements PageLinks {
            /**
             * @param array<string, PageLink> $links
             */
            public function __construct(private array $links)
            {
            }

            public function find(array $ids, string $locale): array
            {
                return isset($this->links[$locale]) ? [9 => $this->links[$locale]] : [];
            }

            public function all(string $locale): array
            {
                return array_values($this->links);
            }
        };
    }
}
