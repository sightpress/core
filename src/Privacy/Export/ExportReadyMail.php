<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Export;

use Psr\Http\Message\ServerRequestFactoryInterface;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\AccountDirectory;
use SightPress\Core\User\Contract\AccountPreferences;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The email that a download of data is ready (GD-3). No link (D30): it says where to find it after signing in.
 */
final readonly class ExportReadyMail
{
    public function __construct(
        private AccountDirectory $accounts,
        private MailSender $mail,
        private TemplateRenderer $templates,
        private ServerRequestFactoryInterface $requests,
        private AccountPreferences $preferences,
        private Translations $translations,
        private Site $site,
    ) {
    }

    /**
     * @param bool $own whether it is the recipient's own data
     */
    public function send(int $recipientId, bool $own): void
    {
        $recipient = $this->accounts->findAccounts([$recipientId])[0] ?? null;
        if ($recipient === null) {
            return;
        }
        $viewer = Viewer::recipient($this->preferences->preferencesOf($recipientId), $this->site);
        $request = $this->requests->createServerRequest('GET', 'https://' . ($this->site->domains[0] ?? 'localhost') . '/')->withAttribute(Viewer::class, $viewer);
        $subject = new Message('Your download from {site} is ready', ['site' => $this->site->name]);
        $context = ['site_name' => $this->site->name, 'name' => $recipient->effectiveName(), 'own' => $own, 'subject' => $subject];
        $this->mail->send(new Email()
            ->to(new Address($recipient->email(), $recipient->effectiveName()))
            ->subject($this->translations->translate($subject, [], $viewer->locale))
            ->text($this->templates->render($request, '@privacy/email/export-ready.txt.twig', $context))
            ->html($this->templates->render($request, '@privacy/email/export-ready.html.twig', $context)));
    }
}
