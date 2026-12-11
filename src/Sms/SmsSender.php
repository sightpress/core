<?php

declare(strict_types=1);

namespace SightPress\Core\Sms;

use Psr\Clock\ClockInterface;
use SightPress\Core\Http\Proxy\ClientAddress;
use SightPress\Core\Http\RateLimit\RateLimiters;
use SightPress\Core\Infrastructure\Sms\PhoneNumbers;
use SightPress\Core\Sms\Contract\SmsRefused;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantConfig;
use SightPress\Module\Exception\SmsException;
use SightPress\Module\Sms\PhoneLineType;
use SightPress\Module\Sms\PhoneLookupResult;
use SightPress\Module\Sms\PhoneNumber;
use SightPress\Module\Sms\SmsFailure;
use SightPress\Module\Sms\SmsMessage;
use SightPress\Module\Sms\SmsConnection;
use SightPress\Module\Sms\SmsProvider;
use SightPress\Module\Sms\SmsPurpose;
use SightPress\Module\Sms\SmsResult;

/**
 * Sends the site's text messages and checks numbers (N-2, ADR-0069), with every guard against misuse in one place
 * (gap 6, SMS pumping): only mobile numbers in the allowed countries, no notifications to numbers that replied STOP,
 * limits per number, client address, account and site, a daily cap on paid lookups, a daily cap on messages that
 * tells the site's admins (H-1.4), and the monthly budget, of which
 * a reserved part is kept for security codes (gap 10). Every message is logged in {@see SmsLog} with the number masked.
 */
final readonly class SmsSender
{
    public function __construct(
        private SmsSetup $setup,
        private SmsLog $log,
        private SmsOptOuts $optOuts,
        private SmsNumberHash $hash,
        private PhoneNumbers $numbers,
        private RateLimiters $limiters,
        private ClockInterface $clock,
        private TenantConfig $config,
        private Site $site,
        private SmsCapNotice $capNotice,
    ) {
    }

    /**
     * Sends one message now. Security codes are counted per number, client address and account; every message per
     * site.
     *
     * @param int|null    $userId whose account it is for, when there is one
     * @param string|null $client the client address that asked for it, for a code someone asked for on a page
     *
     * @throws SmsRefused
     */
    public function send(SmsMessage $message, ?int $userId = null, ?string $client = null): SmsResult
    {
        [$provider] = $this->ready();
        $hash = $this->guard($message, $provider, $userId, $client);

        return $this->transmit($this->log->start($message, $hash, $provider->id(), $userId, $this->clock->now()), $message);
    }

    /**
     * Puts a notification in the outbox for the next `schedule:run` (gap 8), after the checks that don't depend on
     * when it is sent. Returns its id in the log.
     *
     * @param non-empty-string $kind which notification it is, for example `review_request`
     *
     * @throws SmsRefused
     */
    public function queue(SmsMessage $message, ?int $userId, string $kind): int
    {
        [$provider] = $this->ready();
        $this->checkLocally($message->to, $provider);
        if ($this->optOuts->stopped($this->hash->of($message->to))) {
            throw new SmsRefused(SmsError::message(SmsFailure::OptedOut), SmsFailure::OptedOut);
        }

        return $this->log->start($message, $this->hash->of($message->to), $provider->id(), $userId, $this->clock->now(), queued: true, kind: $kind);
    }

    /**
     * Sends a notification from the outbox that {@see SmsLog::claim()} took, with every check again (a STOP reply,
     * the site's limit or the budget may have changed since it was queued). A refused one is marked failed.
     *
     * @throws SmsRefused
     */
    public function deliver(int $id, SmsMessage $message, ?int $userId): SmsResult
    {
        try {
            [$provider] = $this->ready();
            $this->guard($message, $provider, $userId, null);
        } catch (SmsRefused $refused) {
            $this->log->failed($id, $refused->failure->value ?? 'refused', $this->clock->now());

            throw $refused;
        }

        return $this->transmit($id, $message);
    }

    /**
     * Every check before a message goes: the number, STOP replies, the limits and the budget. Returns the number's hash.
     *
     * @throws SmsRefused
     */
    private function guard(SmsMessage $message, SmsProvider $provider, ?int $userId, ?string $client): string
    {
        $this->checkLocally($message->to, $provider);
        $code = $message->purpose === SmsPurpose::SecurityCode;
        $hash = $this->hash->of($message->to);
        if (!$code && $this->optOuts->stopped($hash)) {
            throw new SmsRefused(SmsError::message(SmsFailure::OptedOut), SmsFailure::OptedOut);
        }
        if ($code) {
            $this->limit('sms_client', $client === null ? null : ClientAddress::limitKey($client));
            $this->limit('sms_account', $userId === null ? null : (string) $userId);
            $this->limit('sms_number', $hash);
        }
        $this->limit('sms_site', $this->site->id);
        $this->dailyCap($message->parts());
        if (!$this->budget()->allows($message->parts(), $code)) {
            throw new SmsRefused(new Message('This site has used its text message budget for this month. Ask whoever runs your sites to raise it.'), SmsFailure::NoCredit);
        }

        return $hash;
    }

    /**
     * @throws SmsRefused
     */
    private function transmit(int $id, SmsMessage $message): SmsResult
    {
        [$provider, $connection] = $this->ready();
        try {
            $result = $provider->send($message, $connection);
        } catch (SmsException $exception) {
            $this->log->failed($id, $exception->failure->value, $this->clock->now());

            throw new SmsRefused(SmsError::message($exception->failure), $exception->failure);
        }
        $this->log->sent($id, $result->messageId, $result->parts, $this->clock->now());

        return $result;
    }

    /**
     * Checks that a number can get the site's text messages before anything is sent to it: the kind of number and its
     * country here, then the provider's lookup (which costs money, so it is capped per site and client).
     *
     * @throws SmsRefused
     */
    public function check(PhoneNumber $number, ?string $client = null): PhoneLookupResult
    {
        [$provider, $connection] = $this->ready();
        $country = $this->checkLocally($number, $provider);
        if (!$provider->capabilities()->lookup) {
            return new PhoneLookupResult(true, PhoneLineType::Unknown, $country);
        }
        $this->limit('sms_client', $client === null ? null : ClientAddress::limitKey($client));
        $this->limit('sms_lookup', $this->site->id);
        try {
            $result = $provider->lookup($number, $connection);
        } catch (SmsException $exception) {
            throw new SmsRefused(SmsError::message($exception->failure), $exception->failure);
        }
        if (!$result->valid) {
            throw new SmsRefused(SmsError::message(SmsFailure::InvalidNumber), SmsFailure::InvalidNumber);
        }
        if (!$result->isMobile()) {
            throw new SmsRefused(new Message('This isn’t a mobile number, so it can’t get text messages. Use a mobile number.'), SmsFailure::InvalidNumber);
        }

        return $result;
    }

    public function budget(): SmsBudgetStatus
    {
        $configuration = $this->setup->configuration();

        return new SmsBudgetStatus($this->log->partsIn($this->clock->now()->format('Y-m')), $configuration->budget, min($configuration->reservedForCodes, $configuration->budget));
    }

    /**
     * The countries the site's numbers may be in: the tenant's list, or the country of the site's main language.
     *
     * @return list<string>
     */
    public function countries(): array
    {
        $region = $this->numbers->regionOf($this->site->defaultLocale);

        return $this->config->sms->countries ?? ($region === null ? [] : [$region]);
    }

    /**
     * @return array{SmsProvider, SmsConnection}
     *
     * @throws SmsRefused
     */
    private function ready(): array
    {
        $configuration = $this->setup->configuration();
        if ($configuration->problem !== null || $configuration->provider === null || $configuration->connection === null) {
            throw new SmsRefused(new Message('Text messages aren’t set up for this site.'));
        }

        return [$configuration->provider, $configuration->connection];
    }

    /**
     * @return string the number's country
     *
     * @throws SmsRefused
     */
    private function checkLocally(PhoneNumber $number, SmsProvider $provider): string
    {
        if (!$this->numbers->canReceiveTexts($number)) {
            throw new SmsRefused(new Message('This isn’t a mobile number, so it can’t get text messages. Use a mobile number.'), SmsFailure::InvalidNumber);
        }
        $country = $this->numbers->country($number);
        if ($country === null || !in_array($country, $this->countries(), true) || !$provider->capabilities()->delivers($country)) {
            throw new SmsRefused(SmsError::message(SmsFailure::UnsupportedCountry), SmsFailure::UnsupportedCountry);
        }

        return $country;
    }

    /**
     * Stops every message once the site sent its daily cap of parts today (H-1.4), and tells its admins once a day.
     *
     * @throws SmsRefused
     */
    private function dailyCap(int $parts): void
    {
        $cap = $this->setup->configuration()->dailyCap;
        $now = $this->clock->now();
        if ($cap === 0 || $this->log->partsOn($now) + $parts <= $cap) {
            return;
        }
        $this->capNotice->capReached($now, $cap);

        throw new SmsRefused(new Message('This site has sent as many text messages as it may today. Try again tomorrow, or use your email address.'), SmsFailure::RateLimited);
    }

    /**
     * @throws SmsRefused
     */
    private function limit(string $policy, ?string $key): void
    {
        if ($key === null || $key === '') {
            return;
        }
        $limit = $this->limiters->limiter($policy, $this->site->id . '|' . $key)->consume();
        if (!$limit->isAccepted()) {
            throw new SmsRefused(new Message('Too many text messages were asked for. Try again in {minutes, plural, one {# minute} other {# minutes}}.', [
                'minutes' => max(1, (int) ceil($this->limiters->secondsUntil($limit->getRetryAfter()) / 60)),
            ]), SmsFailure::RateLimited);
        }
    }
}
