<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Logging;

use SightPress\Core\Template\Message;
use Throwable;

/**
 * Finds personal data in text that goes to a log, an error message or the command line, and masks it (H-1.8,
 * ADR-0103): email addresses (also written `%40`), phone numbers (international, or 10 or 11 digits starting with 0),
 * IPv4 and IPv6 addresses, and the values database servers quote in their errors (`Duplicate entry '…'`,
 * `Key (email)=(…)`). Values of known personal fields (`email`, `phone`, `first_name`, `ip`, `password` …) are masked
 * whatever they hold. Each mask says what was there: `[email]`, `[phone]`, `[ip]`, `[name]`, `[value]`, `[secret]`.
 *
 * Masking is on purpose too eager: a server address written as an IP address, or a version such as 1.2.3.4, is
 * masked too.
 */
final class PersonalData
{
    public const string EMAIL = '[email]';

    public const string PHONE = '[phone]';

    public const string IP = '[ip]';

    public const string NAME = '[name]';

    public const string VALUE = '[value]';

    public const string SECRET = '[secret]';

    /**
     * Known personal fields (lower case, `-` read as `_`) and the mask of their value.
     */
    public const array FIELDS = [
        'email' => self::EMAIL,
        'new_email' => self::EMAIL,
        'email_address' => self::EMAIL,
        'recipient' => self::EMAIL,
        'phone' => self::PHONE,
        'phone_number' => self::PHONE,
        'mobile' => self::PHONE,
        'first_name' => self::NAME,
        'last_name' => self::NAME,
        'full_name' => self::NAME,
        'display_name' => self::NAME,
        'user_name' => self::NAME,
        'username' => self::NAME,
        'ip' => self::IP,
        'ip_address' => self::IP,
        'client_ip' => self::IP,
        'remote_addr' => self::IP,
        'password' => self::SECRET,
        'current_password' => self::SECRET,
        'new_password' => self::SECRET,
        'password_confirmation' => self::SECRET,
    ];

    private const string EMAIL_PATTERN = '/[\p{L}\p{N}._%+\-]+(?:@|%40)[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*\.\p{L}{2,}/iu';

    private const string IPV6_PATTERN = '/(?<![\w:.])(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])/i';

    private const string IPV4_PATTERN = '/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?!\d|\.\d)/';

    /** `+44 7700 900123`, `%2B447700900123`, `0044 …`: 7 to 15 digits after the country prefix. */
    private const string INTERNATIONAL_PHONE_PATTERN = '/(?<![\w+%])(?:\+|%2B|00)\d(?:[ .\-\/()]{0,2}\d){6,14}(?![\w])/i';

    /** `07700 900123`, `0612345678`: a national number of 10 or 11 digits, maybe grouped by spaces. */
    private const string NATIONAL_PHONE_PATTERN = '/(?<![\w+.\-\/:])0\d(?: ?\d){8,9}(?![\w.\-\/:]?\d)/';

    /** What database servers quote in an error: MySQL/MariaDB, PostgreSQL. */
    private const array DATABASE_PATTERNS = [
        '/(Duplicate entry )\'(?:[^\'\\\\]|\\\\.)*\'/' => '$1\'' . self::VALUE . '\'',
        '/(Key \((?:[^()]|\([^()]*\))*\))=\((?:[^()]|\([^()]*\))*\)/' => '$1=(' . self::VALUE . ')',
        '/(invalid input (?:syntax|value) for [^:"\n]*: )"(?:[^"\\\\]|\\\\.)*"/i' => '$1"' . self::VALUE . '"',
    ];

    /**
     * The text with every email address, phone number, IP address and quoted database value masked.
     */
    public static function scrub(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        foreach (self::DATABASE_PATTERNS as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        $text = (string) preg_replace(self::EMAIL_PATTERN, self::EMAIL, $text);
        $text = (string) preg_replace_callback(
            self::IPV6_PATTERN,
            static fn (array $match): string => filter_var($match[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? $match[0] : self::IP,
            $text,
        );
        $text = (string) preg_replace_callback(
            self::IPV4_PATTERN,
            static fn (array $match): string => filter_var($match[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? $match[0] : self::IP,
            $text,
        );
        $text = (string) preg_replace(self::INTERNATIONAL_PHONE_PATTERN, self::PHONE, $text);

        return (string) preg_replace(self::NATIONAL_PHONE_PATTERN, self::PHONE, $text);
    }

    /**
     * The mask for a known personal field (`email`, `First-Name` …), or null for any other name.
     */
    public static function maskFor(int|string $field): ?string
    {
        return is_string($field) ? self::FIELDS[str_replace('-', '_', strtolower($field))] ?? null : null;
    }

    /**
     * A message as an en-GB sentence for a log or an exception: values of known personal fields masked, and personal
     * data in the rest masked too. The message itself is unchanged, so a screen can still show the person what they typed.
     */
    public static function message(Message $message): string
    {
        $parameters = [];
        foreach ($message->parameters as $name => $value) {
            $mask = self::maskFor($name);
            $parameters[$name] = $mask ?? $value;
        }

        return self::scrub((string) new Message($message->text, $parameters, $message->lowerFirst));
    }

    /**
     * An exception as plain values for a log line: its class, masked message, code, place, and the exceptions that
     * caused it. No trace, because a trace can hold the values passed to each function.
     *
     * @param (\Closure(string): string)|null $scrub masks a message ({@see scrub()} unless given)
     *
     * @return array{class: class-string, message: string, code: int|string, file: string, previous?: array<string, mixed>}
     */
    public static function throwable(Throwable $exception, ?\Closure $scrub = null, int $depth = 0): array
    {
        $scrub ??= self::scrub(...);
        $code = $exception->getCode();
        $described = [
            'class' => $exception::class,
            'message' => $scrub($exception->getMessage()),
            'code' => is_int($code) || is_string($code) ? $code : 0,
            'file' => $exception->getFile() . ':' . $exception->getLine(),
        ];
        $previous = $exception->getPrevious();
        if ($previous !== null && $depth < 10) {
            $described['previous'] = self::throwable($previous, $scrub, $depth + 1);
        }

        return $described;
    }
}
