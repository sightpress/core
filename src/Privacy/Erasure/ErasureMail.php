<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Erasure;

use DateTimeImmutable;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Log\LoggerInterface;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\Account;
use SightPress\Core\User\Contract\AccountPreferences;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Tells someone that their account will be deleted and how to keep it, and that it is deleted (GD-4). No link (D30), and
 * no name in the second one. An email that can't be sent doesn't stop the deletion.
 */
final readonly class ErasureMail
{
    public function __construct(
        private MailSender $mail,
        private TemplateRenderer $templates,
        private ServerRequestFactoryInterface $requests,
        private AccountPreferences $preferences,
        private Translations $translations,
        private Site $site,
        private LoggerInterface $logger,
    ) {
    }

    public function viewer(Account $account): Viewer
    {
        return Viewer::recipient($account->id() === null ? null : $this->preferences->preferencesOf($account->id()), $this->site);
    }

    public function scheduled(Account $account, DateTimeImmutable $due): void
    {
        $this->send($account->email(), $this->viewer($account), new Message('Your account on {site} will be deleted', ['site' => $this->site->name]), ['due' => $due]);
    }

    public function erased(string $email, Viewer $viewer): void
    {
        $this->send($email, $viewer, new Message('Your account on {site} has been deleted', ['site' => $this->site->name]), ['due' => null]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function send(string $email, Viewer $viewer, Message $subject, array $context): void
    {
        $request = $this->requests->createServerRequest('GET', 'https://' . ($this->site->domains[0] ?? 'localhost') . '/')->withAttribute(Viewer::class, $viewer);
        $context += ['site_name' => $this->site->name, 'subject' => $subject];
        try {
            $this->mail->send(new Email()
                ->to($email)
                ->subject($this->translations->translate($subject, [], $viewer->locale))
                ->text($this->templates->render($request, '@privacy/email/erasure.txt.twig', $context))
                ->html($this->templates->render($request, '@privacy/email/erasure.html.twig', $context)));
        } catch (Throwable $exception) {
            $this->logger->error('An email about deleting an account could not be sent ({kind}).', ['kind' => $exception::class]);
        }
    }
}
