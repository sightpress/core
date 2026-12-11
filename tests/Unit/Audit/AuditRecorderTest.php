<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Audit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Audit\AuditEntry;
use SightPress\Core\Audit\AuditFilter;
use SightPress\Core\Audit\AuditLog;
use SightPress\Core\Audit\AuditRecorder;
use SightPress\Core\Infrastructure\Settings\SettingCatalogue;
use SightPress\Module\Event\MediaChanged;
use SightPress\Module\Event\MediaDeleted;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Module\Event\MediaUploaded;
use SightPress\Module\Event\MenuChanged;
use SightPress\Core\Menu\Contract\MenuName;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Module\Event\PageCreated;
use SightPress\Module\Event\PageMoved;
use SightPress\Module\Event\PageSaved;
use SightPress\Core\Page\Contract\PageTransition;
use SightPress\Module\Event\PageTransitioned;
use SightPress\Core\Page\PageLinkQuery;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Module\Event\RoleChanged;
use SightPress\Core\Rbac\Contract\RoleEdited;
use SightPress\Module\Event\SettingsChanged;
use SightPress\Module\Event\AccountRegistered;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\PageFixture;
use SightPress\Module\Event\AccountChanged;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

#[CoversClass(AuditRecorder::class)]
#[UsesNamespace('SightPress\Core')]
final class AuditRecorderTest extends TestCase
{
    public function testWritesAPlainSentenceForEveryChange(): void
    {
        $pages = new PageFixture();
        $about = $pages->published('About us');
        $media = new BlockFixture([], $pages->database);
        $picture = $media->addMedia();
        $users = new UserRepository($pages->database->entityManager);
        $zoe = new User('zoe@example.org', 'Zoë', 'Ødegaard', 'UTC', new DateTimeImmutable());
        $users->save($zoe);
        $log = new AuditLog($pages->database->connection);
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));
        $recorder = new AuditRecorder($log, new FixedClock(), new PageLinkQuery($pages->database->entityManager, $pages->addresses(), $pages->database->settings()), $media->media(), $users, $pages->site, SettingCatalogue::fromRegistry($registry), $pages->database->settings());
        $page = (int) $about->id();
        $user = (int) $zoe->id();
        $pages->database->settings()->set('people.registration', '1');

        foreach ([
            new PageCreated($page, 'en-GB', 3),
            new PageSaved($page, 'en-GB', 2, 3),
            new PageMoved($page, null, 9, 0, 3, 3),
            new PageTransitioned($page, PageTransition::Submit->value, PageState::Draft->value, PageState::InReview->value, 3, 'Ready'),
            new PageTransitioned(999, PageTransition::Reject->value, PageState::InReview->value, PageState::Draft->value, 4),
            new PageTransitioned($page, PageTransition::Approve->value, PageState::InReview->value, PageState::Approved->value, 4),
            new PageTransitioned($page, PageTransition::Publish->value, PageState::Approved->value, PageState::Published->value, 4),
            new PageTransitioned($page, PageTransition::Unpublish->value, PageState::Published->value, PageState::Draft->value, 4),
            new \SightPress\Module\Event\TranslationPublished($page, 'pt-PT', true, 4, 3),
            new \SightPress\Module\Event\TranslationPublished($page, 'pt-PT', false, 5, 3),
            new MediaUploaded($picture, 'k', MediaKind::Image->value, 3),
            new MediaChanged($picture, 3, ['alt', 'caption']),
            new MediaChanged(999, 3, []),
            new MediaDeleted($picture, 'lighthouse.jpg', 3),
            new MenuChanged(MenuName::Main->value, MenuChanged::MOVED_UP, 5, $page, null, 4),
            new MenuChanged(MenuName::Footer->value, MenuChanged::ADDED, 6, null, 'https://example.org', 4),
            new MenuChanged(MenuName::Footer->value, MenuChanged::REMOVED, 6, null, null, 4),
            new RoleChanged($user, 1, null, 'editor'),
            new RoleChanged(999, 1, 'editor', 'admin'),
            new AccountChanged($user, $user, ['display_name', 'avatar']),
            new SettingsChanged(['site.name', 'site.contact_email', 'branding.logo', 'branding.icon', 'branding.share_image', 'analytics.retention_months', 'site.default_locale', 'site.locales', 'site.default_timezone', 'acme.other'], 1),
            new PageTransitioned($page, PageTransition::Archive->value, PageState::Published->value, PageState::Archived->value, 4),
            new PageTransitioned($page, PageTransition::Restore->value, PageState::Archived->value, PageState::Draft->value, 4),
            new PageTransitioned($page, PageTransition::Trash->value, PageState::Draft->value, PageState::Trash->value, 4),
            new PageTransitioned($page, PageTransition::Untrash->value, PageState::Trash->value, PageState::Draft->value, 4),
            new \SightPress\Module\Event\PageCloned($page, $page, 4),
            new \SightPress\Module\Event\PagePurged(41, 'Old news', [41], 4),
            new \SightPress\Module\Event\PagePurged(42, 'Archive', [42, 43, 44], 4),
            new \SightPress\Module\Event\RedirectChanged(\SightPress\Module\Event\RedirectChanged::ADDED, 'pt-PT', 'antigo', 'novo', 4),
            new \SightPress\Module\Event\RedirectChanged(\SightPress\Module\Event\RedirectChanged::REMOVED, 'en-GB', 'old', null, 4),
            new \SightPress\Module\Event\RedirectChanged(\SightPress\Module\Event\RedirectChanged::REMOVED, 'en-GB', 'old', 'new', 4),
            new \SightPress\Module\Event\RevisionRestored($page, 'pt-PT', 2, 5, 4),
            new \SightPress\Module\Event\PageScheduled($page, new \DateTimeImmutable('2026-12-01 09:00:00'), new \DateTimeImmutable('2026-12-31 18:00:00'), 4),
            new \SightPress\Module\Event\PageScheduled($page, null, new \DateTimeImmutable('2026-12-31 18:00:00'), 4),
            new \SightPress\Module\Event\PageScheduled($page, null, null, 4),
            new \SightPress\Module\Event\ScheduledStepFailed($page, PageTransition::Publish->value, 'the publish checks found errors', 4),
            new \SightPress\Module\Event\ScheduledStepFailed($page, PageTransition::Unpublish->value, 'no permission', null),
            new \SightPress\Module\Event\AccountRegistered($user, 'member'),
            new \SightPress\Module\Event\AccountRegistered($user, 'member', 'editor'),
            new SettingsChanged(['people.registration', 'rbac.registration_role', 'site.visibility', 'people.minimum_age', 'privacy.policy_page', 'privacy.policy_facts', 'privacy.country', 'privacy.dpo', 'privacy.representative_uk', 'privacy.representative_eu', 'privacy.basis.user.account'], 1),
            new \SightPress\Module\Event\SiteModuleChanged('acme.events', 'Events', \SightPress\Module\Event\SiteModuleChanged::ENABLED, 1),
            new \SightPress\Module\Event\SiteModuleChanged('acme.events', 'Events', \SightPress\Module\Event\SiteModuleChanged::DISABLED, 1),
            new \SightPress\Module\Event\SiteModuleChanged('acme.events', 'Events', \SightPress\Module\Event\SiteModuleChanged::DATA_DELETED, null),
            new \SightPress\Module\Event\AnalyticsDataDeleted(1),
            new \SightPress\Module\Event\AssistantUsed(4, 'seo_meta', 'anthropic', 'claude-haiku-5-5', 300, 40, 'ok'),
            new \SightPress\Module\Event\AssistantUsed(null, 'connection_test', 'openai', 'gpt-5', 0, 0, 'invalid_key'),
            new SettingsChanged(['assistant.provider', 'assistant.model', 'assistant.base_url', 'assistant.key', 'assistant.monthly_budget', 'assistant.roles', 'storage.provisioned'], 1),
            new \SightPress\Module\Event\ThemeApplied('acme-harbour', 'Harbour', null, null),
            new \SightPress\Module\Event\ThemeColoursChanged('acme-harbour', 'Harbour', ['dark.link'], 1),
            new \SightPress\Module\Event\ThemeColoursChanged('acme-harbour', 'Harbour', [], 1),
            new \stdClass(),
        ] as $event) {
            $recorder($event);
        }

        $entries = array_reverse($log->find(new AuditFilter(), 50));
        self::assertSame([
            'Started the page “About us”.',
            'Saved “About us” (revision 2).',
            'Moved “About us”.',
            'Sent “About us” for review.',
            'Sent page 999 back to draft.',
            'Approved “About us”.',
            'Published “About us”.',
            'Unpublished “About us”.',
            'Published the European Portuguese translation of “About us”.',
            'Made the European Portuguese translation of “About us” a draft again.',
            'Uploaded “lighthouse.jpg”.',
            'Changed the alt, caption of “lighthouse.jpg”.',
            'Changed the details of file 999.',
            'Deleted “lighthouse.jpg”.',
            'Main menu: Moved up the entry for “About us”.',
            'Footer menu: Added the link to https://example.org.',
            'Footer menu: Removed the link to an address.',
            'Changed the role of Zoë from none to editor.',
            'Changed the role of account 999 from editor to admin.',
            'Changed the display name, avatar of Zoë.',
            'Changed the site settings: Site name, Contact email address, Logo, Icon, Share picture, How long analytics are kept, Main language, Languages, Time zone, acme.other.',
            'Archived “About us”.',
            'Restored “About us” as a draft.',
            'Put “About us” in the trash.',
            'Took “About us” out of the trash.',
            'Copied “About us” as “About us”.',
            'Deleted “Old news” for good.',
            'Deleted “Archive” for good with the 2 pages under it.',
            'Added a redirect from /antigo to /novo (European Portuguese).',
            'Removed the “gone” answer of /old (British English).',
            'Removed the redirect from /old to /new (British English).',
            'Restored the European Portuguese text of “About us” from revision 2 (now revision 5).',
            'Scheduled “About us”: published at 2026-12-01 09:00 UTC; taken off the site at 2026-12-31 18:00 UTC.',
            'Scheduled “About us”: taken off the site at 2026-12-31 18:00 UTC.',
            'Cleared the schedule of “About us”.',
            'Couldn’t publish “About us” on schedule: the publish checks found errors.',
            'Couldn’t take “About us” off the site on schedule: no permission.',
            'Zoë signed up and confirmed their email address, with the “member” role.',
            'Zoë signed up and confirmed their email address. The sign-up role “editor” isn’t safe for people who sign up, so they got “member” instead.',
            'Changed the site settings: Let anyone create an account, Role of people who sign up, Who can read the site, Age people confirm when they sign up, Privacy Policy page, Privacy Policy checked, Country of the site’s owner, Data protection officer, Representative in the UK, Representative in the EU, Lawful basis of user.account.',
            'Turned on Events.',
            'Turned off Events.',
            'Deleted the data of Events.',
            'Deleted all analytics data.',
            'Used the AI assistant (seo meta) with anthropic, claude-haiku-5-5: 340 tokens.',
            'Asked the AI assistant (connection test) with openai, gpt-5, without a suggestion: invalid key.',
            'Changed the site settings: AI service, AI model, AI service address, AI service key, AI assistant budget, Who may use the AI assistant, Cloud storage set up.',
            'Applied the theme Harbour.',
            'Changed the colours of the theme Harbour.',
            'Went back to the colours of the theme Harbour.',
        ], array_map(static fn (AuditEntry $e): string => $e->summary, $entries));
        self::assertSame(['page.submit', 'page', (string) $page, 3, ['from' => 'draft', 'to' => 'in_review', 'comment' => 'Ready']], [$entries[3]->action, $entries[3]->entityType, $entries[3]->entityId, $entries[3]->actorId, $entries[3]->details]);
        self::assertSame(['settings', null], [$entries[20]->entityType, $entries[20]->entityId]);
        self::assertSame(['menu.moved_up', 'main'], [$entries[14]->action, $entries[14]->entityId]);
        self::assertSame(['page.purged', 'page', '42', ['pages' => [42, 43, 44]]], [$entries[27]->action, $entries[27]->entityType, $entries[27]->entityId, $entries[27]->details]);
        self::assertSame(['redirect.added', 'redirect', null, ['locale' => 'pt-PT', 'from' => 'antigo', 'to' => 'novo']], [$entries[28]->action, $entries[28]->entityType, $entries[28]->entityId, $entries[28]->details]);
        self::assertSame(['page.cloned', ['source' => $page]], [$entries[25]->action, $entries[25]->details]);
        self::assertSame(['page.revision_restored', 4, ['locale' => 'pt-PT', 'restored' => 2, 'revision' => 5]], [$entries[31]->action, $entries[31]->actorId, $entries[31]->details]);
        self::assertSame(['page.scheduled', ['publish_at' => '2026-12-01T09:00:00+00:00', 'unpublish_at' => '2026-12-31T18:00:00+00:00']], [$entries[32]->action, $entries[32]->details]);
        self::assertSame(['page.schedule_failed', null, ['transition' => 'unpublish', 'reason' => 'no permission']], [$entries[36]->action, $entries[36]->actorId, $entries[36]->details]);
        self::assertSame(['user.registered', 'user', (string) $user, $user, ['role' => 'member', 'source' => 'self']], [$entries[37]->action, $entries[37]->entityType, $entries[37]->entityId, $entries[37]->actorId, $entries[37]->details]);
        self::assertSame(['role' => 'member', 'refused_role' => 'editor', 'source' => 'self'], $entries[38]->details);
        self::assertSame(['feature.data_deleted', 'feature', 'acme.events', null, ['module' => 'acme.events']], [$entries[42]->action, $entries[42]->entityType, $entries[42]->entityId, $entries[42]->actorId, $entries[42]->details]);
        self::assertSame(['analytics.deleted', 'settings', null, 1, 'Deleted all analytics data.'], [$entries[43]->action, $entries[43]->entityType, $entries[43]->entityId, $entries[43]->actorId, $entries[43]->summary]);
        self::assertSame(['assistant.used', 'assistant', 'seo_meta', 4, ['task' => 'seo_meta', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'input_tokens' => 300, 'output_tokens' => 40, 'outcome' => 'ok']], [$entries[44]->action, $entries[44]->entityType, $entries[44]->entityId, $entries[44]->actorId, $entries[44]->details]);
        self::assertSame(['theme.applied', 'theme', 'acme-harbour', null, ['previous' => null]], [$entries[47]->action, $entries[47]->entityType, $entries[47]->entityId, $entries[47]->actorId, $entries[47]->details]);
        self::assertSame(['theme.colours_changed', ['colours' => ['dark.link']]], [$entries[48]->action, $entries[48]->details]);
        self::assertCount(28, AuditRecorder::EVENTS);
    }

    public function testARegistrationWhileSignUpIsOffCameFromTheOrganisationsDomains(): void
    {
        $pages = new PageFixture();
        $media = new BlockFixture([], $pages->database);
        $users = new UserRepository($pages->database->entityManager);
        $nia = new User('nia@example.org', 'Nia', 'Lind', 'UTC', new DateTimeImmutable());
        $users->save($nia);
        $log = new AuditLog($pages->database->connection);
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));
        $recorder = new AuditRecorder($log, new FixedClock(), new PageLinkQuery($pages->database->entityManager, $pages->addresses(), $pages->database->settings()), $media->media(), $users, $pages->site, SettingCatalogue::fromRegistry($registry), $pages->database->settings());

        $recorder(new AccountRegistered((int) $nia->id(), 'member'));
        $recorder(new SettingsChanged(['people.domain_registration'], 1));
        $recorder(new SettingsChanged(array_map(static fn (string $key): string => 'privacy.retention.' . $key, array_keys(\SightPress\Core\Tenant\TenantRetention::LIMITS)), 1));

        $entries = array_reverse($log->find(new AuditFilter(), 10));
        self::assertSame('Nia registered with their organisation email address and confirmed it, with the “member” role.', $entries[0]->summary);
        self::assertSame(['role' => 'member', 'source' => 'domain'], $entries[0]->details);
        self::assertSame('Changed the site settings: Registration with an organisation email address.', $entries[1]->summary);
        self::assertSame('Changed the site settings: How long the audit log is kept, How long accounts never confirmed are kept, How long invitations are kept, How long 6-digit codes are kept, How long the record of text messages is kept, How long the record of AI assistant use is kept.', $entries[2]->summary);
    }

    public function testWritesASentenceForTextMessagesWithTheNumberMasked(): void
    {
        $pages = new PageFixture();
        $media = new BlockFixture([], $pages->database);
        $log = new AuditLog($pages->database->connection);
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));
        $recorder = new AuditRecorder($log, new FixedClock(), new PageLinkQuery($pages->database->entityManager, $pages->addresses(), $pages->database->settings()), $media->media(), new UserRepository($pages->database->entityManager), $pages->site, SettingCatalogue::fromRegistry($registry), $pages->database->settings());

        foreach ([
            new \SightPress\Core\Sms\Contract\TextMessageTested(null, '+44•••••••456', 'twilio', true),
            new \SightPress\Core\Sms\Contract\TextMessageTested(3, '+44•••••••456', 'twilio', false, 'no_credit'),
            new \SightPress\Core\Sms\Contract\TextMessageOptChanged(new \SightPress\Module\Sms\PhoneNumber('+447400123456'), '+44•••••••456', 'hash', true),
            new \SightPress\Core\Sms\Contract\TextMessageOptChanged(new \SightPress\Module\Sms\PhoneNumber('+447400123456'), '+44•••••••456', 'hash', false),
            new SettingsChanged(['sms.provider', 'sms.account', 'sms.key', 'sms.sender', 'sms.region', 'sms.monthly_budget', 'sms.daily_cap'], null),
        ] as $event) {
            $recorder($event);
        }

        $entries = array_reverse($log->find(new AuditFilter(), 10));
        self::assertSame([
            'Sent a test text message to +44•••••••456 with twilio.',
            'Tried to send a test text message to +44•••••••456 with twilio: no credit.',
            '+44•••••••456 replied STOP: it gets no more text notifications.',
            '+44•••••••456 replied START: it gets text notifications again.',
            'Changed the site settings: Text message provider, Text message account, Text message provider key, Text message sender, Text message provider region, Text message budget, Daily text message limit.',
        ], array_map(static fn (AuditEntry $e): string => $e->summary, $entries));
        self::assertSame(['sms.tested', 'sms', null, null, ['to' => '+44•••••••456', 'provider' => 'twilio']], [$entries[0]->action, $entries[0]->entityType, $entries[0]->entityId, $entries[0]->actorId, $entries[0]->details]);
        self::assertSame(['sms.tested', 3, ['to' => '+44•••••••456', 'provider' => 'twilio', 'failure' => 'no_credit']], [$entries[1]->action, $entries[1]->actorId, $entries[1]->details]);
        self::assertSame(['sms.opted_out', 'sms.opted_in', ['number' => '+44•••••••456']], [$entries[2]->action, $entries[3]->action, $entries[2]->details]);
    }

    public function testWritesASentenceForEachChangeToARole(): void
    {
        $pages = new PageFixture();
        $media = new BlockFixture([], $pages->database);
        $log = new AuditLog($pages->database->connection);
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));
        $recorder = new AuditRecorder($log, new FixedClock(), new PageLinkQuery($pages->database->entityManager, $pages->addresses(), $pages->database->settings()), $media->media(), new UserRepository($pages->database->entityManager), $pages->site, SettingCatalogue::fromRegistry($registry), $pages->database->settings());

        foreach ([
            new RoleEdited(RoleEdited::CREATED, 'shop', 'Shop staff', 1, ['admin.access', 'media.upload']),
            new RoleEdited(RoleEdited::CREATED, 'guest', 'Guest', null),
            new RoleEdited(RoleEdited::RENAMED, 'shop', 'Shop team', 1, from: 'Shop staff'),
            new RoleEdited(RoleEdited::PERMISSIONS, 'shop', 'Shop team', 1, ['menu.manage'], ['media.upload']),
            new RoleEdited(RoleEdited::PERMISSIONS, 'shop', 'Shop team', 1, [], ['menu.manage']),
            new RoleEdited(RoleEdited::DELETED, 'guest', 'Guest', null),
        ] as $event) {
            $recorder($event);
        }

        $entries = array_reverse($log->find(new AuditFilter(entityType: 'role'), 10));
        self::assertSame([
            'Created the role “Shop staff” with admin.access, media.upload.',
            'Created the role “Guest”.',
            'Renamed the role “Shop staff” to “Shop team”.',
            'Changed what the role “Shop team” may do: gave menu.manage; took away media.upload.',
            'Changed what the role “Shop team” may do: took away menu.manage.',
            'Deleted the role “Guest”.',
        ], array_map(static fn ($entry): string => $entry->summary, $entries));
        self::assertSame(['role.created', 'role', 'shop', 1, ['label' => 'Shop staff', 'added' => ['admin.access', 'media.upload']]], [$entries[0]->action, $entries[0]->entityType, $entries[0]->entityId, $entries[0]->actorId, $entries[0]->details]);
        self::assertSame(['label' => 'Shop team', 'from' => 'Shop staff'], $entries[2]->details);
        self::assertSame(['role.permissions_changed', ['label' => 'Shop team', 'added' => ['menu.manage'], 'removed' => ['media.upload']]], [$entries[3]->action, $entries[3]->details]);
        self::assertNull($entries[5]->actorId);
    }
}
