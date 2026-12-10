<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Logging;

use DateTimeInterface;
use JsonSerializable;
use Psr\Http\Message\ServerRequestInterface;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Masks personal data in what goes to a log or an error message ({@see PersonalData}), and also, word for word, the
 * personal values of the request being answered or the command being run: the client's IP address and what was
 * typed in known personal fields (`name`, `first_name`, `email`, `phone`, `password` …). That way a name, which no
 * pattern can recognise, is masked as well when it came with the request.
 *
 * One per tenant; {@see remember()} starts again with each request or command.
 */
final class PersonalDataScrubber
{
    /** Values shorter than this are not masked word for word: they would mask parts of ordinary words. */
    public const int SHORTEST = 3;

    /** Fields of a form that hold a person's name, besides {@see PersonalData::FIELDS}. */
    private const array FORM_FIELDS = ['name' => PersonalData::NAME];

    private const int DEPTH = 8;

    /** @var list<array{string, string}> remembered values and their masks, longest first */
    private array $known = [];

    /**
     * Forgets the last request's values and remembers this one's: the client's IP address and the known personal
     * fields of the query and the form.
     */
    public function rememberRequest(ServerRequestInterface $request): void
    {
        $values = [];
        $address = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        if (is_string($address)) {
            $values[] = [PersonalData::IP, $address];
        }
        $body = $request->getParsedBody();
        foreach ([...$request->getQueryParams(), ...is_array($body) ? $body : []] as $field => $value) {
            $mask = PersonalData::maskFor($field) ?? (is_string($field) ? self::FORM_FIELDS[strtolower($field)] ?? null : null);
            if ($mask !== null && is_string($value)) {
                $values[] = [$mask, $value];
            }
        }
        $this->known = [];
        $this->remember(...$values);
    }

    /**
     * Forgets the last values and remembers these ones: a command's arguments and options of known personal fields
     * (`email`, `first-name` …).
     *
     * @param array<array-key, mixed> $fields
     */
    public function rememberFields(array $fields): void
    {
        $values = [];
        foreach ($fields as $field => $value) {
            $mask = PersonalData::maskFor($field);
            if ($mask !== null && is_string($value)) {
                $values[] = [$mask, $value];
            }
        }
        $this->known = [];
        $this->remember(...$values);
    }

    /**
     * The text with the remembered values and every recognisable piece of personal data masked.
     */
    public function scrub(string $text): string
    {
        foreach ($this->known as [$value, $mask]) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($value, '/') . '(?![\p{L}\p{N}])/iu', $mask, $text);
        }

        return PersonalData::scrub($text);
    }

    /**
     * Any value for a log's context: strings scrubbed, values of known personal fields masked whatever they are,
     * exceptions turned into plain values with a masked message ({@see PersonalData::throwable()}), and other objects
     * into text or their public values.
     */
    public function scrubValue(mixed $value, int|string|null $field = null, int $depth = 0): mixed
    {
        $mask = $field === null ? null : PersonalData::maskFor($field);
        if ($mask !== null && $value !== null && $value !== '') {
            return $mask;
        }

        return match (true) {
            is_string($value) => $this->scrub($value),
            $value === null, is_scalar($value), $value instanceof DateTimeInterface, $value instanceof UnitEnum => $value,
            $depth >= self::DEPTH => '[…]',
            is_array($value) => $this->scrubArray($value, $depth + 1),
            $value instanceof Throwable => PersonalData::throwable($value, $this->scrub(...)),
            $value instanceof Stringable => $this->scrub((string) $value),
            $value instanceof JsonSerializable => $this->scrubValue($value->jsonSerialize(), null, $depth + 1),
            is_object($value) => ['class' => $value::class] + $this->scrubArray(get_object_vars($value), $depth + 1),
            default => '[' . get_debug_type($value) . ']',
        };
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    public function scrubArray(array $values, int $depth = 0): array
    {
        $scrubbed = [];
        foreach ($values as $key => $value) {
            $scrubbed[$key] = $this->scrubValue($value, $key, $depth);
        }

        return $scrubbed;
    }

    /**
     * @param array{string, string} ...$values mask and value
     */
    private function remember(array ...$values): void
    {
        foreach ($values as [$mask, $value]) {
            $value = trim($value);
            if (mb_strlen($value) >= self::SHORTEST && mb_check_encoding($value, 'UTF-8')) {
                $this->known[] = [$value, $mask];
            }
        }
        usort($this->known, static fn (array $a, array $b): int => mb_strlen($b[0]) <=> mb_strlen($a[0]));
    }
}
