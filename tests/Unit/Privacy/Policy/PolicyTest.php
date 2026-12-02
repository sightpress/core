<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Privacy\Policy;

use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Block\Contract\RichText;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\Contract\ProposedText;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Page\Contract\StarterPolicy;
use SightPress\Core\Page\Entity\PageRevision;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Privacy\Command\PrivacyReportCommand;
use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\Contract\PolicyPage;
use SightPress\Core\Privacy\Contract\RetentionPolicy;
use SightPress\Core\Privacy\Http\PolicyHandler;
use SightPress\Core\Privacy\Http\PrivacySettingsHandler;
use SightPress\Core\Privacy\Http\ProcessingRecordHandler;
use SightPress\Core\Privacy\Policy\Controller;
use SightPress\Core\Privacy\Policy\Controllers;
use SightPress\Core\Privacy\Policy\LawfulBases;
use SightPress\Core\Privacy\Policy\PolicyFacts;
use SightPress\Core\Privacy\Policy\PolicyReview;
use SightPress\Core\Privacy\Policy\PolicyText;
use SightPress\Core\Privacy\Policy\PolicyWidget;
use SightPress\Core\Privacy\Policy\ProcessingRecord;
use SightPress\Core\Privacy\Policy\SupervisoryAuthority;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tenant\EnabledModules;
use SightPress\Core\Tenant\OwnerType;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tenant\SiteModules;
use SightPress\Core\Tenant\SiteRepository;
use SightPress\Core\Tests\Support\ArrayCommandInput;
use SightPress\Core\Tests\Support\ArraySiteSettings;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\Tests\Support\RecordingEvents;
use SightPress\Core\Tests\Support\RecordingOutput;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Dashboard\DashboardContext;
use SightPress\Module\Privacy\LawfulBasis;
use SightPress\Module\Privacy\PersonalDataCategory;

/**
 * The generated Privacy Policy, its review and the record of processing on a whole site (GD-5): they say what is on now
 * and nothing else, and the published page never changes by itself.
 */
#[CoversClass(PolicyText::class)]
#[CoversClass(PolicyFacts::class)]
#[CoversClass(PolicyReview::class)]
#[CoversClass(PolicyWidget::class)]
#[CoversClass(ProcessingRecord::class)]
#[CoversClass(LawfulBases::class)]
#[CoversClass(Controllers::class)]
#[CoversClass(Controller::class)]
#[CoversClass(SupervisoryAuthority::class)]
#[CoversClass(PolicyHandler::class)]
#[CoversClass(ProcessingRecordHandler::class)]
#[CoversClass(PrivacySettingsHandler::class)]
#[CoversClass(PrivacyReportCommand::class)]
#[CoversClass(ProposedText::class)]
#[CoversClass(StarterContent::class)]
#[CoversClass(PageRevision::class)]
#[CoversClass(\SightPress\Core\Page\Admin\Http\PageEditorHandler::class)]
#[UsesNamespace('SightPress\Core')]
final class PolicyTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    private KernelSite $site;

    protected function setUp(): void
    {
        $this->site = new KernelSite('policy', locales: ['en-GB', 'pt-PT'], tenant: ['sms' => ['provider' => 'twilio', 'account' => 'AC' . str_repeat('0', 32), 'sender' => 'SightPress']], variables: ['SMS_API_KEY' => 'key']);
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testTheTextSaysWhatIsOnNowInEachLanguage(): void
    {
        $text = $this->html();
        self::assertStringContainsString('Demo is the organisation responsible for your personal information', $text);
        self::assertStringContainsString('Country: United Kingdom.', $text);
        self::assertStringContainsString('<a href="https://ico.org.uk/make-a-complaint/">ICO</a>', $text);
        self::assertStringContainsString('<strong>Your account.</strong>', $text);
        self::assertStringContainsString('<strong>__Host-sightpress_session, sightpress_session.</strong>', $text);
        self::assertStringContainsString('No other company gets your personal information', $text);
        self::assertStringNotContainsString('Twilio', $text);
        self::assertStringContainsString('<h2>Os seus direitos</h2>', $this->html('pt-PT'));
        self::assertSame(new RichText()->clean($text), new RichText()->clean(new RichText()->clean($text)), 'a rich text block keeps it');
        self::assertStringContainsString('<strong>Your account.</strong>', new RichText()->clean($text));
        self::assertStringContainsString('This notice', $this->html(''), 'the site’s own language');

        $this->turn('sms', true);
        $text = $this->html();
        self::assertStringContainsString('<strong>Twilio', $text);
        self::assertStringContainsString('outside the United Kingdom, the European Economic Area and Switzerland. It is protected by:', $text);
        self::assertStringContainsString('United States', $text);
        $this->turn('sms', false);
        self::assertStringNotContainsString('Twilio', $this->html());

        self::assertStringContainsString('Visitor statistics keep no internet address', $this->html());
        $this->turn('analytics', false);
        self::assertStringNotContainsString('Visitor statistics', $this->html());

        Services::get($this->container(), RetentionPolicy::class)->change(['audit_months' => 36], null);
        self::assertStringContainsString('Kept for 36 months.', $this->html());

        $settings = Services::get($this->container(), SiteSettings::class);
        foreach ([SiteProfile::LEGAL_NAME => 'Demo Ltd', SiteProfile::EMAIL => 'hello@example.org', SiteProfile::PHONE => '020 7946 0000', SiteProfile::ADDRESS => '1 High Street', Controllers::COUNTRY => 'DE', Controllers::DPO => 'Dana, dpo@example.org', Controllers::REPRESENTATIVE_UK => 'Rep UK', Controllers::REPRESENTATIVE_EU => 'Rep EU'] as $key => $value) {
            $settings->set($key, $value);
        }
        $text = $this->html();
        foreach (['Demo Ltd is the organisation', 'mailto:hello@example.org', '020 7946 0000', '1 High Street', 'Country: Germany.', 'Data protection officer: Dana, dpo@example.org', 'Rep UK', 'Rep EU', 'the authority of your federal state', 'bfdi.bund.de'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        $settings->set(Controllers::COUNTRY, Controllers::ELSEWHERE);
        self::assertStringContainsString('the data protection authority of the country you live in', $this->html());
    }

    public function testEveryChangeIsNoticedAndThePublishedPageNeverChangesByItself(): void
    {
        $this->starter();
        $review = fn (): array => $this->changes();
        self::assertSame([], $review());
        self::assertTrue(Services::get($this->container(), PolicyReview::class)->wasAccepted());
        $before = $this->published();
        self::assertStringContainsString('Who is responsible', $before);

        $this->turn('sms', true);
        self::assertNotSame([], array_filter($review(), static fn (string $change): bool => str_starts_with($change, 'New: Twilio')));
        $this->turn('sms', false);
        self::assertSame([], $review());
        $this->turn('assistant', true);
        self::assertContains('New: Use of the AI assistant', $review());
        $this->turn('assistant', false);
        $this->turn('analytics', false);
        self::assertSame(['No longer there: Visitor statistics'], $review());
        $this->turn('analytics', true);
        Services::get($this->container(), RetentionPolicy::class)->change(['audit_months' => 36], null);
        self::assertSame(['Changed: The audit log'], $review());
        Services::get($this->container(), SiteSettings::class)->set(SiteProfile::EMAIL, 'hello@example.org');
        self::assertContains('Changed: Who is responsible', $review());
        self::assertSame($before, $this->published(), 'the page is the owner’s');

        $context = self::createStub(DashboardContext::class);
        $context->method('locale')->willReturn('en-GB');
        $context->method('url')->willReturn('/admin/settings/privacy/policy');
        $widget = Services::get($this->container(), PolicyWidget::class);
        self::assertSame(['privacy.policy', 'The Privacy Policy needs a review', 'settings.manage', 5], [$widget->id(), $widget->title(), $widget->permission(), $widget->position()]);
        self::assertStringContainsString('<li>Changed: The audit log</li>', $widget->render($context));
        Services::get($this->container(), PolicyReview::class)->accept();
        self::assertSame('', $widget->render($context));
        Services::get($this->container(), SiteSettings::class)->set(PolicyReview::SETTING, '{"x":["",""],"y":1}');
        self::assertNotSame([], $review());
        Services::get($this->container(), SiteSettings::class)->set(PolicyReview::SETTING, '');
        self::assertSame(['The Privacy Policy hasn’t been compared with what this site keeps yet.'], $review());
    }

    public function testAnAdminReviewsThePolicy(): void
    {
        $this->starter();
        $admin = $this->signIn('admin');
        self::assertSame(403, $this->signIn('editor')->request('GET', PolicyHandler::PATH)->getStatusCode());
        self::assertStringNotContainsString('needs a review', (string) $admin->request('GET', '/admin')->getBody());
        $before = $this->published();
        $this->turn('sms', true);
        self::assertStringContainsString('The Privacy Policy needs a review', (string) $admin->request('GET', '/admin')->getBody());
        $page = (string) $admin->request('GET', PolicyHandler::PATH)->getBody();
        self::assertStringContainsString('New: Twilio', $page);
        self::assertStringContainsString('<div lang="pt-PT" dir="ltr">', $page);
        self::assertStringContainsString('<h3>Your rights</h3>', $page);

        $proposed = $admin->submit(PolicyHandler::PATH, ['op' => 'propose']);
        self::assertSame(303, $proposed->getStatusCode());
        $version = $proposed->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^/admin/pages/\d+/revisions/\d+$#', $version);
        self::assertSame($before, $this->published(), 'visitors still read the old text');
        $diff = (string) $admin->request('GET', $version)->getBody();
        self::assertStringContainsString('Visitors don’t see it', $diff);
        self::assertStringContainsString('Twilio', $diff);
        self::assertSame(1, preg_match('#href="(/admin/pages/\d+\?version=\d+)">Open this version in the editor#', $diff, $link), $diff);
        $editor = (string) $admin->request('GET', $link[1])->getBody();
        self::assertStringContainsString('Nothing changes until you save.', $editor);
        self::assertStringContainsString('Twilio', $editor);
        self::assertStringNotContainsString('Nothing changes until you save.', (string) $admin->request('GET', str_replace('version=', 'version=9', $link[1]))->getBody());

        $admin->submit(PolicyHandler::PATH, ['op' => 'odd']);
        self::assertNotSame([], $this->changes());
        $admin->submit(PolicyHandler::PATH, ['op' => 'accept']);
        self::assertStringContainsString('Nothing has changed.', (string) $admin->request('GET', PolicyHandler::PATH)->getBody());

        $proposals = Services::get($this->container(), ProposedText::class);
        $id = (int) Services::get($this->container(), PolicyPage::class)->id();
        self::assertNull($proposals->propose(999, ['en-GB' => '<p>x</p>'], null));
        self::assertNull($proposals->propose($id, ['cy' => '<p>x</p>'], null));
        self::assertSame([], $proposals->locales(999));
        self::assertFalse($proposals->mayPropose(Actor::anonymous(), 999));
    }

    public function testSomeoneWhoMayNotChangeThePageCannotProposeAText(): void
    {
        $this->starter();
        Services::get($this->container(), \SightPress\Core\Rbac\RoleManager::class)->create('privacy', 'Privacy', ['admin.access', 'privacy.manage']);
        $browser = $this->signIn('privacy');
        self::assertStringNotContainsString('value="propose"', (string) $browser->request('GET', PolicyHandler::PATH)->getBody());
        self::assertSame(403, $browser->submit(PolicyHandler::PATH, ['op' => 'propose'])->getStatusCode());
    }

    public function testASiteWithoutAPolicyPageIsTold(): void
    {
        $admin = $this->signIn('admin');
        self::assertStringContainsString('This site has no Privacy Policy page.', (string) $admin->request('GET', PolicyHandler::PATH)->getBody());
        self::assertSame(PolicyHandler::PATH, $admin->submit(PolicyHandler::PATH, ['op' => 'propose'])->getHeaderLine('Location'));
    }

    public function testTheRecordListsExactlyWhatIsOn(): void
    {
        $admin = $this->signIn('admin');
        self::assertSame(403, $this->signIn('editor')->request('GET', ProcessingRecordHandler::PATH)->getStatusCode());
        $page = (string) $admin->request('GET', ProcessingRecordHandler::PATH)->getBody();
        self::assertStringContainsString('(suggested: you decide)', $page);
        self::assertStringContainsString('No other company gets personal data', $page);
        $this->turn('sms', true);
        $inventory = Services::get($this->container(), PersonalDataInventory::class);
        $record = Services::get($this->container(), ProcessingRecord::class);
        self::assertSame(array_keys($inventory->dataSets()), array_keys($record->dataSets('en-GB')));
        self::assertSame(array_keys($inventory->processors()), array_keys($record->processors('en-GB')));
        self::assertNotSame([], $record->processors('en-GB'));
        self::assertStringContainsString('Yes, or it may be', (string) $admin->request('GET', ProcessingRecordHandler::PATH)->getBody());

        $csv = $admin->request('GET', ProcessingRecordHandler::CSV_PATH);
        self::assertSame(['text/csv; charset=utf-8', 'attachment; filename="record-of-processing-demo.csv"'], [$csv->getHeaderLine('Content-Type'), $csv->getHeaderLine('Content-Disposition')]);
        self::assertStringContainsString("\"What is kept\",Why,", (string) $csv->getBody());
        Services::get($this->container(), SiteSettings::class)->set(SiteProfile::LEGAL_NAME, '=SUM(1,"2")');
        self::assertStringContainsString('"\'=SUM(1,""2"")"', $record->csv('en-GB'));

        $bases = ['privacy__consent' => 'consent'];
        foreach (array_keys($inventory->dataSets()) as $key) {
            $bases += [str_replace('.', '__', $key) => 'suggested'];
        }
        self::assertSame(303, $admin->submit(ProcessingRecordHandler::PATH, $bases)->getStatusCode());
        self::assertSame('consent', $record->dataSets('en-GB')['privacy.consent'][3]);
        self::assertStringContainsString('The lawful bases have been saved.', (string) $admin->request('GET', ProcessingRecordHandler::PATH)->getBody());
        $admin->submit(ProcessingRecordHandler::PATH, $bases);
        self::assertStringContainsString('Nothing was changed.', (string) $admin->request('GET', ProcessingRecordHandler::PATH)->getBody());
        self::assertSame(422, $admin->submit(ProcessingRecordHandler::PATH, ['privacy__consent' => 'magic'] + $bases)->getStatusCode());
        foreach (LawfulBasis::cases() as $basis) {
            self::assertNotSame('', LawfulBases::label($basis)->text);
        }
        $category = new \ReflectionMethod(ProcessingRecord::class, 'category');
        foreach (PersonalDataCategory::cases() as $case) {
            self::assertInstanceOf(Message::class, $category->invoke(null, $case));
        }
    }

    public function testACloudRegionOutsideTheUkAndEeaIsNamedAsATransfer(): void
    {
        $transfer = 'This can be outside the United Kingdom, the European Economic Area and Switzerland.';
        $sites = Services::get($this->site->kernel->container(), SiteRepository::class);
        $box = \SightPress\Core\Tests\Support\SiteFixture::secretBox();
        foreach (['us-east-1' => ['United States', true], 'eu-west-2' => ['United Kingdom', false]] as $region => [$country, $leaves]) {
            $s3 = new \SightPress\Core\Tenant\SiteS3Storage('demo-files', $region, null, 'sites/demo', false, $box->encrypt('key'), $box->encrypt('secret'));
            $sites->save($this->site->site()->withStorage(new \SightPress\Core\Tenant\SiteStorage()->withS3($s3)->switchedToS3()));
            Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
            $text = $this->html();
            self::assertStringContainsString('It is handled in: ' . $country . '.', $text);
            self::assertSame($leaves, str_contains($text, $transfer), $region);
        }

        $processor = new \SightPress\Module\Privacy\ProcessorDeclaration('acme.storage', 'Acme', new \SightPress\Module\Text\Message('Files.'), ['US', 'ZZ']);
        self::assertSame('United States', PolicyText::countries($processor, 'en-GB'));
        self::assertSame([true, true, false, false, false], array_map(SupervisoryAuthority::isTransfer(...), ['US', 'ZZ', 'GB', 'DE', 'CH']));
        self::assertSame(['PT', 'GB', null, null], array_map(SupervisoryAuthority::guess(...), ['Europe/Lisbon', 'Europe/London', 'UTC', 'America/New_York']));
        self::assertNull(SupervisoryAuthority::of(null));
        foreach (['fr-CH' => 'PFPDT', 'de-CH' => 'EDÖB', 'it' => 'IFPDT', 'en-GB' => 'FDPIC'] as $locale => $name) {
            self::assertStringContainsString($name, SupervisoryAuthority::of('CH', $locale)[0] ?? '');
        }
        self::assertSame('Autorité de protection des données (APD)', SupervisoryAuthority::of('BE', 'fr-BE')[0] ?? null);
    }

    public function testThirdPartiesThatStateNoCountryAreSaidSo(): void
    {
        $this->site->remove();
        $this->site = new KernelSite('policy', variables: ['MAILER_DSN' => 'smtps://user:pass@smtp.example.net:465']);
        self::assertStringContainsString('They don’t state in which countries it is handled.', $this->html());
        self::assertContains('Not stated', Services::get($this->container(), ProcessingRecord::class)->processors('en-GB')['mail.smtp'] ?? array_merge(...array_values(Services::get($this->container(), ProcessingRecord::class)->processors('en-GB'))));
    }

    public function testAPersonIsTheControllerByTheNameTheirSiteWasMadeWith(): void
    {
        $site = $this->site->site();
        $person = new Site($site->id, $site->slug, 'My blog', $site->status, OwnerType::Person, $site->domains, $site->databaseDsn, $site->storage, 'en-GB', ['en-GB'], 'Europe/Lisbon', $site->createdAt);
        $settings = new ArraySiteSettings();
        $events = new RecordingEvents();
        $controllers = new Controllers($settings, $person, $events);
        self::assertSame(['My blog', true, 'PT'], [$controllers->current()->name, $controllers->current()->person, $controllers->current()->country]);
        $settings->set(StarterContent::SETTING, '{"owner":"Grace Hopper"}');
        self::assertSame('Grace Hopper', $controllers->current()->name);
        self::assertSame([], $controllers->change([Controllers::DPO => ' '], 1));
        self::assertSame([Controllers::DPO], $controllers->change([Controllers::DPO => ' Dana '], 1));
        self::assertSame('Dana', $controllers->current()->dpo);
        self::assertCount(1, $events->events);
    }

    public function testTheSettingsSayWhoIsResponsible(): void
    {
        $admin = $this->signIn('admin');
        $page = (string) $admin->request('GET', PrivacySettingsHandler::PATH)->getBody();
        self::assertStringContainsString('<option value="GB" selected>United Kingdom</option>', $page);
        $values = ['op' => 'controller', 'country' => 'FR', 'dpo' => 'Dana', 'representative_uk' => '', 'representative_eu' => ''];
        self::assertSame(303, $admin->submit(PrivacySettingsHandler::PATH, $values)->getStatusCode());
        $page = (string) $admin->request('GET', PrivacySettingsHandler::PATH)->getBody();
        self::assertStringContainsString('Who is responsible has been saved.', $page);
        self::assertStringContainsString('<option value="FR" selected>France</option>', $page);
        $admin->submit(PrivacySettingsHandler::PATH, $values);
        self::assertStringContainsString('Nothing was changed.', (string) $admin->request('GET', PrivacySettingsHandler::PATH)->getBody());
        $refused = $admin->submit(PrivacySettingsHandler::PATH, ['country' => 'XX'] + $values);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('href="#controller-country"', (string) $refused->getBody());
        $admin->submit(PrivacySettingsHandler::PATH, ['country' => Controllers::ELSEWHERE] + $values);
        self::assertStringContainsString('<option value="other" selected>', (string) $admin->request('GET', PrivacySettingsHandler::PATH)->getBody(), 'the choice is remembered');
    }

    public function testTheCommandPrintsTheRecord(): void
    {
        $tenant = $this->site->kernel->container();
        $command = new PrivacyReportCommand(Services::get($tenant, SiteRepository::class), Services::get($tenant, SiteContainerFactory::class));
        self::assertSame(['site:privacy:report', ['slug', 'format']], [$command->name(), array_map(static fn ($parameter): string => $parameter->name, $command->parameters())]);
        self::assertStringContainsString('record of processing', $command->description());
        $run = static function (string $format) use ($command): array {
            $output = new RecordingOutput();

            return [$command->run(new ArrayCommandInput(['slug' => 'demo'], ['format' => $format]), $output), implode("\n", [...$output->lines, ...$output->errors])];
        };
        self::assertSame([1, 'There is no format "pdf": use text, csv, json.'], $run('pdf'));
        [$code, $text] = $run('');
        self::assertSame(0, $code);
        self::assertStringContainsString('  What is kept: Your account', $text);
        self::assertStringContainsString('The Privacy Policy needs a review:', $text);
        self::assertStringContainsString('"What is kept",Why', $run('csv')[1]);
        $data = json_decode($run('json')[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(['controller', 'data_sets', 'processors'], array_keys($data));
        Services::get($this->container(), PolicyReview::class)->accept();
        self::assertStringContainsString('The Privacy Policy was checked since the last change.', $run('text')[1]);
    }

    private function container(): ContainerInterface
    {
        return $this->site->container();
    }

    private function html(string $locale = 'en-GB'): string
    {
        return Services::get($this->container(), StarterPolicy::class)->html($locale, '/contact');
    }

    /**
     * @return list<string>
     */
    private function changes(): array
    {
        $translations = Services::get($this->container(), Translations::class);

        return array_map(static fn (Message $change): string => $translations->translate($change, [], 'en-GB'), Services::get($this->container(), PolicyReview::class)->changes());
    }

    private function turn(string $module, bool $on): void
    {
        $modules = Services::get($this->site->kernel->container(), SiteModules::class);
        $on ? $modules->turnOn($this->site->site(), $module, null) : $modules->turnOff($this->site->site(), $module, null);
        Services::get($this->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
        self::assertSame($on, Services::get($this->container(), EnabledModules::class)->has($module));
    }

    private function starter(): void
    {
        Services::get($this->container(), StarterContent::class)->create('Ada Lovelace', 'https://example.org', 'ada@example.org', null);
    }

    private function published(): string
    {
        $page = (string) new Browser($this->site->kernel, 'http://example.org')->request('GET', '/privacy')->getBody();
        self::assertSame(1, preg_match('#<main.*</main>#s', $page, $main));
        self::assertCount(6, Services::get($this->container(), PageRepository::class)->children(null));

        return $main[0];
    }

    private function signIn(string $role): Browser
    {
        $users = Services::get($this->container(), UserRepository::class);
        $user = new User($role . '@example.org', 'Ada', 'Lovelace', 'Europe/London', new DateTimeImmutable());
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), new DateTimeImmutable());
        $user->activate(new DateTimeImmutable());
        $users->save($user);
        $roles = Services::get($this->container(), RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole($role) ?? throw new LogicException($role));
        $browser = new Browser($this->site->kernel, 'http://example.org');
        self::assertSame(303, $browser->submit('/login', ['email' => $role . '@example.org', 'password' => self::PASSWORD])->getStatusCode());

        return $browser;
    }
}
