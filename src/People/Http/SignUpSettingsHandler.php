<?php

declare(strict_types=1);

namespace SightPress\Core\People\Http;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Auth\Contract\AgeConfirmation;
use SightPress\Core\Auth\Contract\DomainRegistration;
use SightPress\Core\Auth\Contract\SignUp;
use SightPress\Core\Template\Message;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\SignUpRoles;
use SightPress\Module\Event\SettingsChanged;
use SightPress\Core\Site\Contract\SiteSettings;
use Slim\Exception\HttpForbiddenException;

/**
 * `/admin/settings/sign-up` — "Sign-up": whether anyone may create an account on the site (off by default: only
 * invited people join) and the role they get; and, when the organisation offers domain registration to this
 * members-only site (X-7), whether the site keeps it on — admins can only turn it off. The role list only has sign-up-safe roles (ADR-0014), and the server
 * refuses any other, whatever is sent. Needs `settings.manage`; changes are announced and audited
 * ({@see SettingsChanged}).
 */
final readonly class SignUpSettingsHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/settings/sign-up';

    public const string PERMISSION = 'settings.manage';

    /** The stored sign-up role (the rbac module's setting). */
    public const string ROLE_SETTING = 'rbac.registration_role';

    public function __construct(
        private AdminScreens $screens,
        private FormValidator $validator,
        private SiteSettings $settings,
        private SignUpRoles $registrationRole,
        private EventDispatcherInterface $events,
        private DomainRegistration $domainRegistration,
    ) {
    }

    /**
     * @param array<string, string>       $roles   sign-up-safe roles, name => label
     * @param non-empty-list<string>|null $domains the organisation's domains when it offers domain registration to
     *                                             this site (X-7); null otherwise, and the question isn't asked
     */
    public static function form(array $roles, ?array $domains = null): Form
    {
        $fields = [
            new Field('open', 'Let anyone create an account', FieldType::Checkbox, hint: 'When this is off, only people you invite can join. When it is on, the sign-in page has a “Create an account” link, and people confirm their email address with a code before they can sign in.', required: false),
            new Field('role', 'Role of people who sign up', FieldType::Select, hint: 'Only roles that are safe to give to people you don’t know are listed. “Member” can read members-only pages and nothing more.', choices: $roles),
            new Field('age_check', 'Ask people to confirm their age', FieldType::Checkbox, hint: 'People who create an account must tick a box to say that they are old enough. The box is never ticked for them, and their answer isn’t kept.', required: false),
            new Field('age', 'Youngest age', FieldType::Select, hint: 'The age at which someone can agree to this themselves is 13 in the UK and from 13 to 16 in the countries of the EU. This isn’t legal advice.', choices: array_combine(range(AgeConfirmation::MIN, AgeConfirmation::MAX), array_map(strval(...), range(AgeConfirmation::MIN, AgeConfirmation::MAX)))),
        ];
        if ($domains !== null) {
            $fields[] = new Field(
                'domain_registration',
                'Registration with an organisation email address',
                FieldType::Radios,
                hint: new Message('Your organisation lets people with an email address at {domains} create an account on members-only sites, even when anyone else can’t. They confirm their address with a code and get the role above.', ['domains' => Message::list($domains)]),
                choices: [
                    DomainRegistration::TENANT => 'On, as your organisation set it',
                    DomainRegistration::OFF => 'Off for this site',
                ],
            );
        }

        return Form::create('sign-up', ...$fields);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!$actor->has(self::PERMISSION)) {
            throw new HttpForbiddenException($request);
        }
        $roles = $this->registrationRole->choices();
        $open = SignUp::isOpen($this->settings->get(SignUp::SETTING));
        $current = $this->registrationRole->forNewAccount();
        $domains = $this->domainRegistration->offered();
        $age = AgeConfirmation::required($this->settings->get(AgeConfirmation::SETTING));
        $form = self::form($roles, $domains)->withValues([
            'open' => $open ? '1' : '',
            'role' => $current,
            'age_check' => $age === null ? '' : '1',
            'age' => (string) ($age ?? AgeConfirmation::DEFAULT),
            'domain_registration' => $this->domainRegistration->isTurnedOff() ? DomainRegistration::OFF : DomainRegistration::TENANT,
        ]);
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            $form = $this->validator->submit(self::form($roles, $domains), is_array($body) ? $body : []);
            if ($form->isValid()) {
                try {
                    $changed = $this->save($form, $open);
                } catch (\DomainException $exception) {
                    $changed = null;
                    $form = $form->withErrors(['role' => $exception->getMessage()]);
                }
                if ($changed !== null) {
                    if ($changed !== []) {
                        $this->events->dispatch(new SettingsChanged($changed, $actor->userId));
                    }

                    return $this->screens->redirect($request, self::PATH, $changed === [] ? 'Nothing was changed.' : 'The sign-up settings have been saved.');
                }
            }
        }

        return $this->screens->render($request, '@people/sign-up.html.twig', [
            'form' => $form,
            'action' => self::PATH,
            'open' => $open,
            'role' => $roles[$current] ?? $current,
            'settings_path' => '/admin/settings',
        ], $form->submitted && !$form->isValid() ? 422 : 200);
    }

    /**
     * @return list<string> keys of the settings that changed
     *
     * @throws \DomainException when the role isn't sign-up-safe
     */
    private function save(Form $form, bool $open): array
    {
        $changed = [];
        $role = $form->text('role');
        if ($role !== $this->registrationRole->name()) {
            $this->registrationRole->change($role);
            $changed[] = self::ROLE_SETTING;
        }
        $wanted = $form->value('open') === '1';
        if ($wanted !== $open) {
            $this->settings->set(SignUp::SETTING, $wanted ? '1' : '0');
            $changed[] = SignUp::SETTING;
        }
        $age = $form->value('age_check') === '1' ? $form->text('age') : '';
        if ($age !== (string) AgeConfirmation::required($this->settings->get(AgeConfirmation::SETTING))) {
            $this->settings->set(AgeConfirmation::SETTING, $age);
            $changed[] = AgeConfirmation::SETTING;
        }
        if ($form->has('domain_registration') && ($form->text('domain_registration') === DomainRegistration::OFF) !== $this->domainRegistration->isTurnedOff()) {
            $this->settings->set(DomainRegistration::SETTING, $form->text('domain_registration'));
            $changed[] = DomainRegistration::SETTING;
        }

        return $changed;
    }
}
