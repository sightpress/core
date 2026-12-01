<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\ContactDetailsBlock;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use Symfony\Component\Translation\Translator;

#[CoversClass(ContactDetailsBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class ContactDetailsBlockTest extends TestCase
{
    private CoreSiteDatabase $database;

    private ContactDetailsBlock $type;

    protected function setUp(): void
    {
        $this->database = new CoreSiteDatabase();
        $this->type = new ContactDetailsBlock(PageFixture::site(['en-GB']), $this->database->settings(), new Translations(new Translator('en-GB')));
        $this->database->settings()->set(SiteProfile::ADDRESS, "12 <Quay> Street\nLondon");
        $this->database->settings()->set(SiteProfile::PHONE, '+44 20 7946-0018');
        $this->database->settings()->set(SiteProfile::EMAIL, 'hello@example.org');
    }

    public function testDescribesItself(): void
    {
        self::assertSame(['contact_details', 'Contact details', 1, null, []], [$this->type->name(), $this->type->label(), $this->type->version(), $this->type->structuredData([], new PlainBlockContext()), $this->type->a11yRules()]);
        self::assertSame(['a' => 1], $this->type->upgradeData(1, ['a' => 1]));
        self::assertFalse($this->type->schema()['additionalProperties']);
        self::assertSame(['background', 'width', 'spacing'], array_map(static fn (BlockOption $option): string => $option->value, $this->type->styles()->options));
    }

    public function testShowsTheProfileAndFollowsIt(): void
    {
        self::assertSame(
            '<div class="block-contact-details"><address><p class="block-contact-details__name">Demo</p><p>12 &lt;Quay&gt; Street<br>London</p><p>Phone: <a href="tel:+442079460018">+44 20 7946-0018</a></p><p>Email: <a href="mailto:hello@example.org">hello@example.org</a></p></address>'
            . '<p class="block-contact-details__hours"><strong>Opening hours:</strong><br>Mon: 10–18<br>Tue: closed</p></div>',
            $this->type->render(['opening_hours' => "Mon: 10–18\nTue: closed"], new PlainBlockContext()),
        );
        $this->database->settings()->set(SiteProfile::PHONE, '+44 20 7946 0999');
        $this->database->settings()->set(SiteProfile::LEGAL_NAME, 'Demo Trust');
        $html = $this->type->render([], new PlainBlockContext());
        self::assertStringContainsString('tel:+442079460999', $html);
        self::assertStringContainsString('Demo Trust', $html);
    }

    public function testLeavesOutWhatTheEditorHides(): void
    {
        $hidden = ['hide_name' => true, 'hide_address' => true, 'hide_phone' => true, 'hide_email' => true];

        self::assertSame(['', ''], [$this->type->render($hidden, new PlainBlockContext()), $this->type->renderMarkdown($hidden, new PlainBlockContext())]);
        self::assertSame('<div class="block-contact-details"><p class="block-contact-details__hours"><strong>Opening hours:</strong><br>Daily</p></div>', $this->type->render($hidden + ['opening_hours' => 'Daily'], new PlainBlockContext()));
    }

    public function testMarkdown(): void
    {
        self::assertSame(
            "**Demo**\n\n12 \\<Quay\\> Street\\\nLondon\n\nPhone: [+44 20 7946-0018](tel:+442079460018)\n\nEmail: [hello@example.org](mailto:hello@example.org)\n\n**Opening hours:**\\\nMon\\\nTue",
            $this->type->renderMarkdown(['opening_hours' => "Mon\nTue"], new PlainBlockContext()),
        );
    }
}
