<?php

declare(strict_types=1);

namespace SightPress\Core\Sms;

use DateTimeImmutable;
use SightPress\Core\Infrastructure\Mail\MailSender;
use SightPress\Core\Rbac\Contract\PermissionHolders;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Core\User\Contract\AccountDirectory;
use SightPress\Core\User\Contract\AccountPreferences;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Tells the site's admins (everyone with `sms.manage`) by email, once a day, that the site reached its daily cap of
 * text messages and sending stopped until midnight UTC (H-1.4). Many codes to many numbers in a day is what SMS
 * pumping looks like, so the email says where to look. No number or message text is in it.
 */
final readonly class SmsCapNotice
{
    /** The day (UTC, `Y-m-d`) the admins were last told. */
    public const string NOTIFIED = 'sms.daily_cap_notified';

    public function __construct(
        private SiteSettings $settings,
        private PermissionHolders $holders,
        private AccountDirectory $accounts,
        private AccountPreferences $preferences,
        private Translations $translations,
        private MailSender $mail,
        private Site $site,
    ) {
    }

    /**
     * @return bool whether anyone was told now (false: they already were today)
     */
    public function capReached(DateTimeImmutable $now, int $cap): bool
    {
        $day = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        if ($this->settings->get(self::NOTIFIED) === $day) {
            return false;
        }
        $this->settings->set(self::NOTIFIED, $day);
        foreach ($this->accounts->findAccounts($this->holders->userIdsWith(SmsModule::MANAGE)) as $admin) {
            if (!$admin->isActive()) {
                continue;
            }
            $locale = Viewer::recipient($this->preferences->preferencesOf((int) $admin->id()), $this->site)->locale;
            $text = fn (Message $message): string => $this->translations->translate($message, [], $locale);
            $this->mail->send(new Email()
                ->to(new Address($admin->email(), $admin->effectiveName()))
                ->subject($text(new Message('Text messages stopped for today on {site}', ['site' => $this->site->name])))
                ->text(implode("\n\n", [
                    $text(new Message('Hello {name},', ['name' => $admin->effectiveName()])),
                    $text(new Message('{site} has sent {cap, plural, one {# text message part} other {# text message parts}} today, its daily limit, so no more are sent until midnight UTC. Codes to sign in by text wait until then too.', ['site' => $this->site->name, 'cap' => $cap])),
                    $text(new Message('Many codes to many numbers in one day can mean someone is using a form of the site to send texts at your cost. Check the latest messages under Text messages in the admin panel. Whoever runs your sites can change the daily limit.')),
                ])));
        }

        return true;
    }
}
