<?php

declare(strict_types=1);

namespace SightPress\Core\Content;

use Closure;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Module\Block\CodeHighlighter;
use SightPress\Module\Block\CodeLanguage;
use SightPress\Module\Block\CodeToken;
use Throwable;
use Psr\Container\ContainerInterface;

/**
 * The languages the `code` block offers: core's and those modules that are on register (ADR-0079), by id and alias.
 * Splits code into tokens with the language's highlighter, built when it is first needed. Whatever a highlighter does
 * (fails, or gives tokens that aren't the code exactly), the code itself is always shown: as one plain token.
 */
final class CodeLanguageCatalogue
{
    /** @var array<string, CodeLanguage> by id, in the order of their names */
    private array $languages = [];

    /** @var array<string, string> alias => id */
    private array $aliases = [];

    /** @var array<string, CodeHighlighter> */
    private array $highlighters = [];

    /**
     * @param list<CodeLanguage>                               $languages
     * @param Closure(class-string<CodeHighlighter>): mixed $build
     */
    public function __construct(array $languages = [], private readonly ?Closure $build = null)
    {
        usort($languages, static fn (CodeLanguage $a, CodeLanguage $b): int => strcasecmp($a->label, $b->label));
        foreach ($languages as $language) {
            $this->languages[$language->id] = $language;
            foreach ($language->aliases as $alias) {
                $this->aliases[$alias] = $language->id;
            }
        }
    }

    public static function fromRegistry(ModuleRegistry $registry, ContainerInterface $container): self
    {
        return new self(
            array_map(static fn ($registered): CodeLanguage => $registered->item, $registry->codeLanguages()),
            static fn (string $class): mixed => $container->get($class),
        );
    }

    /**
     * @return array<string, string> id => name, in the order of the names
     */
    public function labels(): array
    {
        return array_map(static fn (CodeLanguage $language): string => $language->label, $this->languages);
    }

    public function get(string $id): ?CodeLanguage
    {
        return $this->languages[$id] ?? $this->languages[$this->aliases[$id] ?? ''] ?? null;
    }

    /**
     * @return list<CodeToken> whose text, joined, is the code exactly
     */
    public function tokens(string $code, string $language): array
    {
        if ($code === '') {
            return [];
        }
        $found = $this->get($language);
        try {
            $tokens = $found?->highlighter === null ? [] : [...$this->highlighter($found->highlighter)->highlight($code, $found->id)];
        } catch (Throwable) {
            $tokens = [];
        }
        $joined = implode('', array_map(static fn (CodeToken $token): string => $token->text, $tokens));

        return $joined === $code ? array_values($tokens) : [new CodeToken($code)];
    }

    /**
     * @param class-string<CodeHighlighter> $class
     */
    private function highlighter(string $class): CodeHighlighter
    {
        if (!isset($this->highlighters[$class])) {
            $highlighter = $this->build === null ? new $class() : ($this->build)($class);
            if (!$highlighter instanceof CodeHighlighter) {
                throw new \UnexpectedValueException(sprintf('%s is not a code highlighter.', $class));
            }
            $this->highlighters[$class] = $highlighter;
        }

        return $this->highlighters[$class];
    }
}
