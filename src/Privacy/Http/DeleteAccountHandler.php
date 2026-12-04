<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Auth\Contract\PasswordCheck;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Http\Session\Flash;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Privacy\DataSetSummaries;
use SightPress\Core\Privacy\Erasure\ErasureRefused;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\Accounts;

/**
 * *My account → Delete your account* (`/account/delete`, GD-4): what is deleted and what stays, until when it can be
 * undone, and the person's password. A critical action (N-6). Afterwards they are signed out everywhere.
 */
final readonly class DeleteAccountHandler implements RequestHandlerInterface
{
    public const string PATH = '/account/delete';

    public function __construct(
        private TemplateRenderer $templates,
        private ResponseFactoryInterface $responses,
        private FormValidator $validator,
        private DataSetSummaries $summaries,
        private PrivacyText $text,
        private Accounts $accounts,
        private PasswordCheck $passwords,
        private Erasures $erasures,
        private ClockInterface $clock,
        private Site $site,
    ) {
    }

    public static function form(): Form
    {
        return Form::create('delete-account', new Field('current_password', 'Current password', FieldType::Password, hint: 'So we know it is you.', autocomplete: 'current-password'));
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $userId = Actor::fromRequest($request)->userId;
        $account = $userId === null ? null : $this->accounts->findAccount($userId);
        if ($userId === null || $account === null) {
            return $this->redirect('/login?' . http_build_query(['return' => self::PATH]));
        }
        $form = self::form();
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            $form = $this->validator->submit($form, is_array($body) ? $body : []);
            $problem = $form->isValid() ? $this->passwords->problem($request, $account, $form->text('current_password')) : null;
            if ($problem !== null) {
                $form = $form->withErrors(['current_password' => $problem]);
            }
            if ($form->isValid()) {
                try {
                    $this->erasures->schedule($userId, $userId, $this->clock->now());

                    return $this->signedOut($request);
                } catch (ErasureRefused $refused) {
                    $form = $form->withErrors(['current_password' => $refused->text]);
                }
            }
        }

        return $this->templates->response($request, '@privacy/delete-account.html.twig', [
            'title' => $this->text->core(new Message('Delete your account'), $this->text->locale($request)),
            'site_name' => $this->site->name,
            'messages' => Flash::take(Session::fromRequest($request)),
            'sets' => $this->summaries->of($request),
            'days' => $this->erasures->graceDays(),
            'email' => $account->email(),
            'form' => $form,
            'action' => self::PATH,
        ], $form->submitted && !$form->isValid() ? 422 : 200)->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function signedOut(ServerRequestInterface $request): ResponseInterface
    {
        $session = Session::fromRequest($request);
        $session->invalidate();
        $days = $this->erasures->graceDays();
        Flash::add($session, $days === 0
            ? new Message('Your account is deactivated and you are signed out. It will be deleted within a few minutes.')
            : new Message('Your account is deactivated and you are signed out. It will be deleted in {days, plural, one {# day} other {# days}}. To keep it, sign in before then.', ['days' => $days]));

        return $this->redirect('/login');
    }

    private function redirect(string $path): ResponseInterface
    {
        return $this->responses->createResponse(303)->withHeader('Location', $path)->withHeader('Cache-Control', 'no-store');
    }
}
