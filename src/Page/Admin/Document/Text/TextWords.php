<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Text;

use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;

/**
 * The words of the text-only editor in one admin language (its markers, labels and yes/no), and patterns that read
 * them back. Reading also accepts the British English words, so a document written in one language reads in another.
 */
final class TextWords
{
    /** @var array<string, string> */
    private array $said = [];

    public function __construct(
        private readonly ?Translations $translations,
        public readonly string $locale,
    ) {
    }

    /**
     * @param array<string, string|int> $parameters
     */
    public function say(string|Message $text, array $parameters = []): string
    {
        $message = Message::of($text);
        $key = $message->text . "\0" . json_encode([...$message->parameters, ...$parameters]);

        return $this->said[$key] ??= $this->translations === null ? (string) new Message($message->text, [...$message->parameters, ...$parameters]) : $this->translations->translate($message, $parameters, $this->locale);
    }

    /**
     * A regular expression for a translated text with places: each `{name}` of `$groups` becomes that group.
     *
     * @param array<string, string> $groups placeholder => what it matches, such as `\d+`; read back by name
     */
    public function pattern(string $text, array $groups): string
    {
        $alternatives = [];
        $places = array_combine(array_keys($groups), array_map(static fn (string $name): string => '{' . $name . '}', array_keys($groups)));
        foreach (array_unique([$this->say($text, $places), (string) new Message(Message::of($text)->text, $places)]) as $said) {
            $alternatives[] = strtr(preg_quote($said, '~'), array_combine(array_map(static fn (string $name): string => '\\{' . $name . '\\}', array_keys($groups)), array_map(static fn (string $name, string $group): string => '(?<' . $name . '>' . $group . ')', array_keys($groups), array_values($groups))));
        }

        return '~^(?:' . implode('|', $alternatives) . ')$~iuJ';
    }

    /**
     * The text in this language and in British English, lower-cased, to compare what was typed with.
     *
     * @return list<string>
     */
    public function both(string|Message $text): array
    {
        return array_values(array_unique([mb_strtolower($this->say($text)), mb_strtolower((string) Message::of($text))]));
    }
}
