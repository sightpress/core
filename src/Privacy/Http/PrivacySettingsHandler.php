<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Page\Contract\PageLinks;
use SightPress\Core\Privacy\Contract\PolicyPage;
use SightPress\Core\Privacy\Contract\RetentionPolicy;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Event\SettingsChanged;
use SightPress\Core\Privacy\PrivacyModule;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\TenantRetention;
use Symfony\Component\Validator\Constraints\Length;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Privacy\Policy\Controllers;
use SightPress\Core\Privacy\Policy\PolicyText;
use SightPress\Core\Privacy\Policy\SupervisoryAuthority;
use Slim\Exception\HttpForbiddenException;

/**
 * *Settings → Privacy* (`/admin/settings/privacy`, GD-2): how long the site keeps each kind of personal data, each a
 * labelled select within the limits whoever runs the site set, with what happens to older records. Saving is audited.
 * Needs `privacy.manage`.
 */
final readonly class PrivacySettingsHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/settings/privacy';

    /** Lengths offered, when the limits allow them; the default and both limits are always offered too. */
    private const array DAYS = [1, 2, 3, 7, 14, 30, 60, 90, 180, 365, 730];

    private const array MONTHS = [2, 3, 6, 12, 13, 18, 24, 36, 48, 60, 72, 84];

    public function __construct(
        private AdminScreens $screens,
        private FormValidator $validator,
        private RetentionPolicy $retention,
        private PolicyPage $policy,
        private PageLinks $pages,
        private SiteSettings $settings,
        private EventDispatcherInterface $events,
        private Site $site,
        private Controllers $controllers,
        private PrivacyText $text,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!$actor->has(PrivacyModule::MANAGE)) {
            throw new HttpForbiddenException($request);
        }
        $form = $this->form();
        $values = [];
        foreach ($this->retention->keys() as $key) {
            $values[$key] = (string) $this->retention->value($key);
        }
        $form = $form->withValues($values);
        $policy = $this->policyForm();
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            if ($policy !== null && is_array($body) && ($body['op'] ?? null) === 'policy') {
                return $this->savePolicy($request, $policy, $body, $form, $actor->userId);
            }
            if (is_array($body) && ($body['op'] ?? null) === 'controller') {
                return $this->saveController($request, $body, $form, $policy, $actor->userId);
            }
            $form = $this->validator->submit($this->form(), is_array($body) ? $body : []);
            if ($form->isValid()) {
                $chosen = [];
                foreach ($this->retention->keys() as $key) {
                    $chosen[$key] = (int) $form->text($key);
                }
                $changed = $this->retention->change($chosen, $actor->userId);

                return $this->screens->redirect($request, self::PATH, $changed === [] ? new Message('Nothing was changed.') : new Message('How long personal data is kept has been saved. Older records are deleted within a day.'));
            }
        }

        return $this->show($request, $form, $policy);
    }

    /**
     * @param array<mixed> $body
     */
    private function savePolicy(ServerRequestInterface $request, Form $policy, array $body, Form $retention, ?int $actorId): ResponseInterface
    {
        $form = $this->validator->submit($policy, $body);
        if (!$form->isValid()) {
            return $this->show($request, $retention, $form);
        }
        $changed = $form->text('policy_page') !== (string) $this->policy->id();
        if ($changed) {
            $this->settings->set(PolicyPage::SETTING, $form->text('policy_page'));
            $this->events->dispatch(new SettingsChanged([PolicyPage::SETTING], $actorId));
        }

        return $this->screens->redirect($request, self::PATH, $changed ? new Message('The Privacy Policy page has been saved. Forms that ask for personal data link to it.') : new Message('Nothing was changed.'));
    }

    /**
     * @param array<mixed> $body
     */
    private function saveController(ServerRequestInterface $request, array $body, Form $retention, ?Form $policy, ?int $actorId): ResponseInterface
    {
        $form = $this->validator->submit($this->controllerForm($request), $body);
        if (!$form->isValid()) {
            return $this->show($request, $retention, $policy, $form);
        }
        $changed = $this->controllers->change([
            Controllers::COUNTRY => $form->text('country'),
            Controllers::DPO => $form->text('dpo'),
            Controllers::REPRESENTATIVE_UK => $form->text('representative_uk'),
            Controllers::REPRESENTATIVE_EU => $form->text('representative_eu'),
        ], $actorId);

        return $this->screens->redirect($request, self::PATH, $changed === [] ? new Message('Nothing was changed.') : new Message('Who is responsible has been saved. Review the Privacy Policy to show it there.'));
    }

    private function controllerForm(ServerRequestInterface $request): Form
    {
        $locale = $this->text->locale($request);
        $countries = [];
        foreach (array_keys(SupervisoryAuthority::ALL) as $code) {
            $countries[$code] = PolicyText::country($code, $locale);
        }
        asort($countries, SORT_LOCALE_STRING);
        $countries[Controllers::ELSEWHERE] = new Message('Another country');
        $controller = $this->controllers->current();
        $length = static fn (): Length => new Length(max: 300, maxMessage: '{field} must be {{ limit }} characters or fewer');

        return Form::create(
            'controller',
            new Field('country', 'Country', FieldType::Select, hint: 'Where the site’s owner is. It says which supervisory authority people can complain to.', choices: $countries),
            new Field('dpo', 'Data protection officer', hint: 'How to reach them, for example a name and an email address. Only some organisations need one.', required: false, constraints: [$length()]),
            new Field('representative_uk', 'Representative in the UK', hint: 'A name and an address. Only if the owner is outside the UK and offers something to people in it.', required: false, constraints: [$length()]),
            new Field('representative_eu', 'Representative in the EU', hint: 'A name and an address. Only if the owner is outside the EU and offers something to people in it.', required: false, constraints: [$length()]),
        )->withValues([
            'country' => $controller->country ?? ($this->settings->get(Controllers::COUNTRY) === Controllers::ELSEWHERE ? Controllers::ELSEWHERE : ''),
            'dpo' => $controller->dpo ?? '',
            'representative_uk' => $controller->representativeUk ?? '',
            'representative_eu' => $controller->representativeEu ?? '',
        ]);
    }

    private function show(ServerRequestInterface $request, Form $form, ?Form $policy, ?Form $controller = null): ResponseInterface
    {
        $failed = array_find([$form, $policy, $controller], static fn (?Form $one): bool => $one !== null && $one->submitted && !$one->isValid());

        return $this->screens->render($request, '@privacy/settings.html.twig', [
            'form' => $form,
            'policy' => $policy,
            'controller' => $controller ?? $this->controllerForm($request),
            'policy_path' => PolicyHandler::PATH,
            'record_path' => ProcessingRecordHandler::PATH,
            'failed' => $failed,
            'action' => self::PATH,
        ], $failed === null ? 200 : 422);
    }

    /**
     * Which page is the Privacy Policy; null on a site without pages.
     */
    private function policyForm(): ?Form
    {
        $choices = [];
        foreach ($this->pages->all($this->site->defaultLocale) as $page) {
            $choices[$page->id] = new Message('{title} ({url})', ['title' => $page->title, 'url' => $page->url]);
        }
        if ($choices === []) {
            return null;
        }

        return Form::create(
            'privacy-policy',
            new Field('policy_page', 'Privacy Policy page', FieldType::Select, hint: 'Forms that ask for personal data link to this page, once it is published.', choices: $choices),
        )->withValues(['policy_page' => (string) $this->policy->id()]);
    }

    public function form(): Form
    {
        $fields = [];
        foreach ($this->retention->keys() as $key) {
            [$label, $hint] = self::texts($key);
            $fields[] = new Field($key, $label, FieldType::Select, $hint, choices: $this->choices($key));
        }

        return Form::create('privacy', ...$fields);
    }

    /**
     * @return array<int, Message> days or months => label
     */
    private function choices(string $key): array
    {
        $limit = $this->retention->limit($key);
        $months = TenantRetention::inMonths($key);
        $values = array_filter([...($months ? self::MONTHS : self::DAYS), $limit['default'], $limit['min'], $limit['max']], static fn (int $value): bool => $value >= $limit['min'] && $value <= $limit['max']);
        $values = array_values(array_unique($values));
        sort($values);
        $choices = [];
        foreach ($values as $value) {
            $choices[$value] = match (true) {
                $months && $value === $limit['default'] => new Message('{count, plural, one {# month} other {# months}} (suggested)', ['count' => $value]),
                $months => new Message('{count, plural, one {# month} other {# months}}', ['count' => $value]),
                $value === $limit['default'] => new Message('{count, plural, one {# day} other {# days}} (suggested)', ['count' => $value]),
                default => new Message('{count, plural, one {# day} other {# days}}', ['count' => $value]),
            };
        }

        return $choices;
    }

    /**
     * @return array{Message, Message} the label and what the choice does
     */
    private static function texts(string $key): array
    {
        return match ($key) {
            TenantRetention::AUDIT => [new Message('Audit log'), new Message('Entries older than this are deleted. Until then they show who changed what, for the site’s security.')],
            TenantRetention::UNVERIFIED => [new Message('Accounts never confirmed'), new Message('Accounts whose email address was never confirmed are deleted this long after they were made.')],
            TenantRetention::INVITATIONS => [new Message('Invitations'), new Message('Invitations are deleted this long after they expired or were accepted, with the name and email address in them.')],
            TenantRetention::CODES => [new Message('6-digit codes'), new Message('Used and expired codes are deleted after this. Only a scrambled form of each is kept anyway.')],
            TenantRetention::SMS => [new Message('Text messages sent'), new Message('The record of each text message, with its text and the masked number, is deleted after this.')],
            TenantRetention::ASSISTANT => [new Message('Use of the AI assistant'), new Message('The record of what the assistant was used for and how much is deleted after this. A shorter time can’t keep a whole month for the budget.')],
            default => [new Message('Other personal data'), new Message('Records older than this are deleted.')],
        };
    }
}
