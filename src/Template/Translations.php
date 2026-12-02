<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use SightPress\Core\Tenant\LocaleFallback;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * Translates interface text from XLIFF catalogues (ADR-0090). Every domain has one **language file**
 * (`<domain>.<lang>.xlf`) with all its texts, in the wording of the language's main country, and one **region file**
 * (`<domain>.<lang>-<REGION>.xlf`) per region people can choose, with only the texts that differ there. A text is looked
 * up in the region's file, then its parent region's ({@see LocaleFallback}: `es-419` for Latin America), then the
 * language's, then the same way in the tenant's admin language and in en-GB. The en-GB text is the message id, so a
 * missing translation still reads well. The result is formatted with ICU MessageFormat ({@see Message::format()}).
 *
 * A package without a language file (the layout before 0.6: one full file per region) uses its closest region's file,
 * as before: `pt-BR` uses `pt-PT`.
 */
final class Translations
{
    public const string SOURCE_LOCALE = 'en-GB';

    /** The file of a catalogue folder that says which of its languages people are offered; the others are drafts. */
    public const string OFFERED = 'offered.php';

    /** @var array<string, array<string, list<string>>> domain => locale => the locales of the files to look in */
    private array $chains = [];

    /** @var array<string, string> */
    private array $choices = [];

    private readonly string $default;

    /**
     * @param list<string>                $locales the regions people can choose
     * @param array<string, list<string>> $files   domain => the locales it has a file for
     */
    public function __construct(
        private readonly TranslatorBagInterface $catalogues,
        private readonly array $locales = [self::SOURCE_LOCALE],
        private readonly string $fallbackLocale = self::SOURCE_LOCALE,
        private readonly array $files = [],
    ) {
        $this->default = LocaleFallback::chain($fallbackLocale, $locales, self::SOURCE_LOCALE)[0];
    }

    /**
     * Loads every `<domain>.<locale>.xlf` file from the given folders. In a folder with an `offered.php`, the files of
     * languages and regions that aren't in it are left out: they are drafts nobody has reviewed yet.
     *
     * @param list<string> $directories
     * @param bool         $drafts      whether to use and offer the drafts too
     */
    public static function fromDirectories(array $directories, string $fallbackLocale = self::SOURCE_LOCALE, bool $drafts = false): self
    {
        $paths = [];
        $files = [];
        $regions = [];
        $hidden = [];
        foreach ($directories as $directory) {
            $offered = $drafts ? null : self::offered($directory);
            $found = glob(rtrim($directory, '/') . '/*.*.xlf');
            foreach ($found === false ? [] : $found as $file) {
                [$domain, $locale] = explode('.', basename($file, '.xlf'), 2);
                $isRegion = LocaleFallback::hasRegion($locale);
                if ($offered !== null && !in_array($locale, $isRegion ? $offered : array_map(LocaleFallback::language(...), $offered), true)) {
                    $hidden[] = $locale;

                    continue;
                }
                $paths[$locale][] = [$domain, $file];
                $files[$domain][] = $locale;
                if ($isRegion) {
                    $regions[] = $locale;
                }
            }
        }
        $regions = array_values(array_unique(array_diff([self::SOURCE_LOCALE, ...$regions], $hidden)));
        sort($regions);
        $default = LocaleFallback::chain($fallbackLocale, $regions, in_array(LocaleFallback::language($fallbackLocale), array_map(LocaleFallback::language(...), $hidden), true) ? self::SOURCE_LOCALE : $fallbackLocale)[0];

        return new self(
            new XliffCatalogues($paths),
            array_values(array_unique([$default, ...$regions])),
            $fallbackLocale,
            array_map(static fn (array $locales): array => array_values(array_unique($locales)), $files),
        );
    }

    /**
     * The languages and regions a catalogue folder offers, or null when it doesn't say (all of them).
     *
     * @return list<string>|null
     */
    public static function offered(string $directory): ?array
    {
        $file = rtrim($directory, '/') . '/' . self::OFFERED;
        $offered = is_file($file) ? require $file : null;

        return is_array($offered) ? array_values(array_filter($offered, is_string(...))) : null;
    }

    /**
     * The tenant's admin language, used when nothing else is chosen (en-GB unless the tenant says otherwise).
     */
    public function defaultLocale(): string
    {
        return $this->fallbackLocale;
    }

    /**
     * The regions interface text can be shown in, the tenant's admin language first; never a language without a region.
     *
     * @return list<string>
     */
    public function locales(): array
    {
        return $this->locales;
    }

    /**
     * The region, one of {@see locales()}, whose wording a viewer's locale gets.
     */
    public function catalogueLocale(string $locale): string
    {
        return $this->choices[$locale] ??= LocaleFallback::chain($locale, $this->locales, $this->default)[0];
    }

    /**
     * @param array<string, mixed> $parameters added to the message's own; messages among them are translated too
     */
    public function translate(Message|LanguageName|string $message, array $parameters, string $locale, string $domain = 'messages'): string
    {
        if ($message instanceof LanguageName) {
            return $message->in($this->catalogueLocale($locale));
        }
        $message = Message::of($message);
        $values = [];
        foreach ([...$message->parameters, ...$parameters] as $name => $value) {
            $values[(string) $name] = match (true) {
                $value instanceof Message => $this->translate($value, [], $locale, $domain),
                $value instanceof LanguageName => $value->in($this->catalogueLocale($locale)),
                $value instanceof DateExample => $value->in($this->catalogueLocale($locale)),
                is_string($value), is_int($value), is_float($value), $value === null => $value,
                $value instanceof \Stringable => (string) $value,
                is_bool($value) => $value ? 1 : 0,
                default => '',
            };
        }
        [$text, $written] = $this->find($message->text, $domain, $locale);
        $text = $values === [] ? $text : Message::format($text, $values, $this->formatLocale($locale, $written));

        return $message->lowerFirst ? mb_lcfirst($text) : $text;
    }

    /**
     * @return array{string, ?string} the text, and the locale of the file it is from
     */
    private function find(string $text, string $domain, string $locale): array
    {
        foreach ($this->chains[$domain][$locale] ??= $this->chain($domain, $locale) as $file) {
            $catalogue = $this->catalogues->getCatalogue($file);
            if ($catalogue->defines($text, $domain)) {
                return [$catalogue->get($text, $domain), $file];
            }
        }

        return [$text, null];
    }

    /**
     * The locales of the files to look in, best first.
     *
     * @return list<string>
     */
    private function chain(string $domain, string $locale): array
    {
        $files = $this->files[$domain] ?? [];
        $chain = [];
        foreach ([$locale, $this->fallbackLocale, self::SOURCE_LOCALE] as $wanted) {
            $lineage = array_values(array_intersect(LocaleFallback::lineage($wanted), $files));
            // With a language file, the language's other regions have nothing to add to it.
            $complete = in_array(LocaleFallback::language($wanted), $files, true);
            $chain = [...$chain, ...($complete ? $lineage : LocaleFallback::matches($wanted, $files))];
        }

        return array_values(array_unique($chain));
    }

    /**
     * The locale a text's values are written in: the region chosen, unless the text is in a language people can't
     * choose (a module's own), whose plurals it then needs.
     */
    private function formatLocale(string $locale, ?string $written): string
    {
        $region = $this->catalogueLocale($locale);

        return $written === null || $written === $region || $this->speaks($region, $written) || !$this->speaks($locale, $written) ? $region : $written;
    }

    private function speaks(string $locale, string $written): bool
    {
        return LocaleFallback::language($locale) === LocaleFallback::language($written);
    }
}
