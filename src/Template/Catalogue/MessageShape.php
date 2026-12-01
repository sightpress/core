<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Catalogue;

/**
 * The parts of a text that a translation must keep: its values (`{name}`, the validator's `{{ limit }}`), the branches
 * of its plurals and choices, and its tags. The words around them are the translator's. How many plural forms there
 * are is too: only the exact ones (`=0`) and `other` have to be the same.
 */
final class MessageShape
{
    private int $at = 0;

    /** @var list<string> */
    private array $parts = [];

    private function __construct(private readonly string $text)
    {
    }

    /**
     * What the text is made of, in no particular order, each part once.
     *
     * @return list<string>
     */
    public static function of(string $text): array
    {
        preg_match_all('/\{\{\s*[^{}]*\}\}/', $text, $values);
        preg_match_all('/<\/?[a-z][^<>]*>/i', $text, $tags);
        $parts = [...array_map(static fn (string $value): string => (string) preg_replace('/\s+/', ' ', $value), $values[0]), ...$tags[0]];
        $message = (string) preg_replace('/\{\{\s*[^{}]*\}\}/', '', $text);
        // A text without values is shown as it is, never read as an ICU message.
        if (str_contains($message, '{')) {
            $reader = new self($message);
            $reader->message();
            $parts = [...$parts, ...$reader->parts];
        }
        $parts = array_values(array_unique($parts));
        sort($parts);

        return $parts;
    }

    /**
     * Reads up to the end of the text, or to the brace that ends this branch.
     */
    private function message(): void
    {
        while ($this->at < strlen($this->text) && $this->text[$this->at] !== '}') {
            match ($this->text[$this->at]) {
                "'" => $this->quote(),
                '{' => $this->argument(),
                default => $this->at++,
            };
        }
    }

    /**
     * An apostrophe in front of a brace starts a quoted passage, up to the next apostrophe; `l'{name}` is no value.
     */
    private function quote(): void
    {
        $this->at++;
        if (in_array($this->text[$this->at] ?? '', ['{', '}'], true)) {
            $end = strpos($this->text, "'", $this->at);
            $this->at = $end === false ? strlen($this->text) : $end + 1;
        }
    }

    private function argument(): void
    {
        $this->at++;
        $name = $this->word(',}');
        $kind = $this->take(',') ? $this->word(',}') : '';
        $this->parts[] = '{' . $name . ($kind === '' ? '' : ', ' . $kind) . '}';
        if ($this->take(',')) {
            while ($this->at < strlen($this->text) && $this->text[$this->at] !== '}') {
                $branch = $this->word('{}');
                if (!$this->take('{')) {
                    break;
                }
                if ($kind === 'select' || $branch === 'other' || str_starts_with($branch, '=')) {
                    $this->parts[] = '{' . $name . ', ' . $kind . ', ' . $branch . '}';
                }
                $this->message();
                $this->take('}');
                $this->at += strspn($this->text, " \n\t", $this->at);
            }
        }
        $this->take('}');
    }

    private function word(string $until): string
    {
        $length = strcspn($this->text, $until, $this->at);
        $word = trim(substr($this->text, $this->at, $length));
        $this->at += $length;

        return $word;
    }

    private function take(string $character): bool
    {
        if (($this->text[$this->at] ?? '') !== $character) {
            return false;
        }
        $this->at++;

        return true;
    }
}
