<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy;

use SightPress\Core\Rbac\Contract\AdminAccessMiddleware;
use SightPress\Core\Privacy\Command\ExportUserCommand;
use SightPress\Core\Privacy\Command\PurgeCommand;
use SightPress\Core\Privacy\Consent\ConsentData;
use SightPress\Core\Privacy\Consent\YourConsents;
use SightPress\Core\Privacy\Contract\PersonRefs;
use SightPress\Core\Privacy\Contract\PolicyPage;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Auth\Contract\DeactivatedSignIn;
use SightPress\Core\Privacy\Command\EraseUserCommand;
use SightPress\Core\Privacy\Command\ReapplyErasuresCommand;
use SightPress\Core\Page\Contract\StarterPolicy;
use SightPress\Core\Privacy\Command\PrivacyReportCommand;
use SightPress\Core\Privacy\Http\PolicyHandler;
use SightPress\Core\Privacy\Http\ProcessingRecordHandler;
use SightPress\Core\Privacy\Policy\Controllers;
use SightPress\Core\Privacy\Policy\LawfulBases;
use SightPress\Core\Privacy\Policy\PolicyFacts;
use SightPress\Core\Privacy\Policy\PolicyReview;
use SightPress\Core\Privacy\Policy\PolicyText;
use SightPress\Core\Privacy\Policy\PolicyWidget;
use SightPress\Core\Privacy\Policy\ProcessingRecord;
use SightPress\Core\Privacy\Erasure\CancelErasure;
use SightPress\Core\Privacy\Erasure\ErasureJob;
use SightPress\Core\Privacy\Erasure\ErasureKey;
use SightPress\Core\Privacy\Erasure\ErasureLog;
use SightPress\Core\Privacy\Erasure\ErasureLogData;
use SightPress\Core\Privacy\Erasure\ErasureMail;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Privacy\Erasure\PersonEraser;
use SightPress\Core\Privacy\Erasure\ReapplyErasures;
use SightPress\Core\Privacy\Erasure\SignedInDevices;
use SightPress\Core\Privacy\Http\DeleteAccountHandler;
use SightPress\Core\Privacy\Http\DeleteUserHandler;
use SightPress\Core\Privacy\Http\UserDataTarget;
use SightPress\Module\Event\AccountChanged;
use SightPress\Core\Privacy\Export\DataExports;
use SightPress\Core\Privacy\Export\ExportBuilder;
use SightPress\Core\Privacy\Export\ExportJob;
use SightPress\Core\Privacy\Export\ExportReadyMail;
use SightPress\Core\Privacy\Http\DownloadHandler;
use SightPress\Core\Privacy\Http\UserDataHandler;
use SightPress\Core\Privacy\Http\YourDataHandler;
use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\Contract\RetentionPolicy;
use SightPress\Core\Privacy\Http\PrivacySettingsHandler;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Module\Admin\AdminMenuItem;
use SightPress\Module\Routing\Route;
use SightPress\Module\Access\Permission;
use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\ModuleRequirement;

/**
 * Privacy & data protection (GD-1, D43–D51, ADR-0075): the inventory of personal data every module declares, the
 * third parties the site uses, and the permission to manage them. Required: a site always knows what it keeps.
 */
final class PrivacyModule implements ModuleInterface
{
    public const string ID = 'privacy';

    public const string MANAGE = 'privacy.manage';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            self::ID,
            '0.1.0',
            [new ModuleRequirement('site', '^0.1'), new ModuleRequirement('rbac', '^0.1'), new ModuleRequirement('admin', '^0.1'), new ModuleRequirement('user', '^0.1'), new ModuleRequirement('page', '^0.1')],
            required: true,
        );
    }

    public function register(ModuleRegistrar $registrar): void
    {
        $services = $registrar->services();
        $services->autowire(PersonalDataInventory::class, public: true);
        $services->autowire(RetentionPolicy::class, public: true);
        foreach ([PrivacyPurge::class, PrivacyPurgeJob::class, PrivacySettingsHandler::class] as $class) {
            $services->autowire($class);
        }
        $registrar->subscribers()->listen(ScheduleDue::class, PrivacyPurgeJob::class);
        $registrar->commands()->add(PurgeCommand::class);
        $registrar->migrations()->add(new PrivacyMigrations());
        foreach ([PrivacyRequests::class, PersonRefs::class, RetentionText::class, PrivacyText::class, DataSetSummaries::class, ExportBuilder::class, DataExports::class, ExportReadyMail::class, ExportJob::class, RequestData::class, YourDataHandler::class, DownloadHandler::class, UserDataHandler::class] as $class) {
            $services->autowire($class);
        }
        $services->autowire(PolicyPage::class, public: true);
        $services->autowire(YourConsents::class);
        $services->autowire(ConsentData::class);
        $registrar->privacy()->addProvider(RequestData::class);
        $registrar->privacy()->addProvider(ConsentData::class);
        $registrar->subscribers()->listen(ScheduleDue::class, ExportJob::class);
        $registrar->commands()->add(ExportUserCommand::class);
        foreach ([ErasureKey::class, ErasureLog::class, ErasureLogData::class, PersonEraser::class, SignedInDevices::class, ErasureMail::class, Erasures::class, ErasureJob::class, CancelErasure::class, ReapplyErasures::class, UserDataTarget::class, DeleteAccountHandler::class, DeleteUserHandler::class] as $class) {
            $services->autowire($class);
        }
        foreach ([Controllers::class, LawfulBases::class, PolicyFacts::class, PolicyReview::class, PolicyWidget::class, PolicyText::class, ProcessingRecord::class, PolicyHandler::class, ProcessingRecordHandler::class] as $class) {
            $services->autowire($class);
        }
        $services->autowire(PolicyText::class, StarterPolicy::class, public: true);
        $registrar->dashboard()->add(PolicyWidget::class);
        $registrar->commands()->add(PrivacyReportCommand::class);
        $registrar->routes()->add(new Route('privacy.policy', PolicyHandler::PATH, PolicyHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $registrar->routes()->add(new Route('privacy.record', ProcessingRecordHandler::PATH, ProcessingRecordHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $registrar->routes()->add(new Route('privacy.record.csv', ProcessingRecordHandler::CSV_PATH, ProcessingRecordHandler::class, ['GET'], [AdminAccessMiddleware::class]));
        $registrar->privacy()->addProvider(ErasureLogData::class);
        $registrar->subscribers()->listen(ScheduleDue::class, ErasureJob::class);
        $registrar->subscribers()->listen(DeactivatedSignIn::class, CancelErasure::class);
        $registrar->subscribers()->listen(AccountChanged::class, CancelErasure::class);
        $registrar->commands()->add(EraseUserCommand::class);
        $registrar->commands()->add(ReapplyErasuresCommand::class);
        $routes = $registrar->routes();
        $routes->add(new Route('privacy.delete_account', DeleteAccountHandler::PATH, DeleteAccountHandler::class, ['GET', 'POST']));
        $routes->add(new Route('privacy.delete_user', DeleteUserHandler::PATH, DeleteUserHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $routes->add(new Route('privacy.your_data', YourDataHandler::PATH, YourDataHandler::class, ['GET', 'POST']));
        $routes->add(new Route('privacy.download', DownloadHandler::PATH . '/{' . DownloadHandler::ID_ATTRIBUTE . '}', DownloadHandler::class, ['GET']));
        $routes->add(new Route('privacy.user_data', UserDataHandler::PATH, UserDataHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $registrar->views()->add(self::ID, dirname(__DIR__, 2) . '/resources/views/privacy');
        $registrar->routes()->add(new Route('privacy.settings', PrivacySettingsHandler::PATH, PrivacySettingsHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $registrar->adminMenu()->add(new AdminMenuItem('privacy.settings', 'Privacy', 'privacy.settings', self::MANAGE, 'admin.settings', 45));
        $services->autowire(MailerProcessors::class);
        $registrar->privacy()->addProcessors(MailerProcessors::class);
        $registrar->permissions()->add(new Permission(
            self::MANAGE,
            'Manage privacy',
            'See what personal data the site keeps and who it is shared with, choose how long it is kept, and answer people’s requests for their data.',
            ['admin'],
        ));
    }
}
