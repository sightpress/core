<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Privacy\DataSetSummaries;
use SightPress\Core\Privacy\Erasure\ErasureRefused;
use SightPress\Core\Privacy\Erasure\Erasures;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\Message;
use SightPress\Core\User\Contract\Account;
use Slim\Exception\HttpForbiddenException;

/**
 * *People → (person) → Data → Delete this account* (`/admin/users/{id}/delete`, GD-4): what goes and what stays, then
 * after the grace period (signing in cancels it) or at once, and cancelling a deletion that waits. For people who manage
 * people or privacy; nobody deletes their own account here. A critical action (N-6).
 *
 * POST `op=delete|cancel`.
 */
final readonly class DeleteUserHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/users/{id}/delete';

    public const string LATER = 'later';

    public const string NOW = 'now';

    public function __construct(
        private AdminScreens $screens,
        private FormValidator $validator,
        private UserDataTarget $target,
        private DataSetSummaries $summaries,
        private Erasures $erasures,
        private ClockInterface $clock,
    ) {
    }

    public static function path(int $id): string
    {
        return str_replace('{id}', (string) $id, self::PATH);
    }

    public function form(Account $account): Form
    {
        $days = $this->erasures->graceDays();

        return Form::create(
            'delete-user',
            new Field('when', 'When', FieldType::Radios, choices: [
                self::LATER => $days === 0
                    ? new Message('Within a few minutes')
                    : new Message('In {days, plural, one {# day} other {# days}}. Until then the person can keep their account by signing in', ['days' => $days]),
                self::NOW => new Message('Now. This can’t be undone'),
            ]),
            new Field('sure', new Message('Delete the account of {name}', ['name' => $account->effectiveName()]), FieldType::Checkbox, requiredMessage: 'Tick the box to say that you want to delete this account'),
        )->withValues(['when' => self::LATER]);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$actorId, $account, $userId] = $this->target->of($request);
        if ($actorId === $userId) {
            throw new HttpForbiddenException($request, 'Delete your own account on My account.');
        }
        $form = $this->form($account);
        $back = UserDataHandler::path($userId);
        $now = $this->clock->now();
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            $body = is_array($body) ? $body : [];
            if (($body['op'] ?? null) === 'cancel') {
                return $this->screens->redirect($request, $back, $this->erasures->cancel($userId, $actorId, $now)
                    ? new Message('The account of {name} won’t be deleted.', ['name' => $account->effectiveName()])
                    : new Message('Nothing was changed.'));
            }
            $name = $account->effectiveName();
            $form = $this->validator->submit($form, $body);
            if ($form->isValid()) {
                try {
                    return $this->delete($request, $form->text('when') === self::NOW, $userId, $actorId, $name);
                } catch (ErasureRefused $refused) {
                    $form = $form->withErrors(['sure' => $refused->text]);
                }
            }
        }

        return $this->screens->render($request, '@privacy/delete-user.html.twig', [
            'name' => $account->effectiveName(),
            'back' => $back,
            'sets' => $this->summaries->of($request),
            'waiting' => $this->erasures->waiting($userId),
            'form' => $form,
            'action' => self::path($userId),
        ], $form->submitted && !$form->isValid() ? 422 : 200);
    }

    private function delete(ServerRequestInterface $request, bool $now, int $userId, int $actorId, string $name): ResponseInterface
    {
        $at = $this->clock->now();
        if (!$now) {
            $this->erasures->schedule($userId, $actorId, $at);

            return $this->screens->redirect($request, UserDataHandler::path($userId), new Message('{name} can’t sign in any more. The account will be deleted at the end of the waiting time.', ['name' => $name]));
        }

        return $this->erasures->eraseNow($userId, $actorId, $at)
            ? $this->screens->redirect($request, '/admin/users', new Message('The account is deleted. What the person wrote stays, under “Former user”.'))
            : $this->screens->redirect($request, UserDataHandler::path($userId), new Message('The account couldn’t be deleted now. It will be tried again within an hour.'));
    }
}
