<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Template;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\TemplatePaths;
use SightPress\Core\Template\Translations;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * French, German and Italian (I-7), drafts included: plurals the way each language counts, starter pages in every one,
 * and text messages that fit the GSM-7 alphabet, so a code is one message part.
 */
#[CoversNothing]
final class NewLanguagesTest extends TestCase
{
    private const string GSM = '@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà^{}[~]|€' . "'\\\n\r";

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function plurals(): iterable
    {
        yield 'French treats 0 as singular' => ['fr-FR', ['0 jour', '1 jour', '2 jours', "1\u{202F}000\u{202F}000 de jours"]];
        yield 'German' => ['de-DE', ['0 Tage', '1 Tag', '2 Tage', '1.000.000 Tage']];
        yield 'Italian' => ['it-IT', ['0 giorni', '1 giorno', '2 giorni', '1.000.000 di giorni']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('plurals')]
    public function testPlurals(string $locale, array $expected): void
    {
        $translations = self::translations();

        self::assertSame($expected, array_map(
            static fn (int $count): string => $translations->translate(new Message('{count, plural, one {# day} other {# days}}', ['count' => $count]), [], $locale),
            [0, 1, 2, 1_000_000],
        ));
    }

    public function testEveryLanguageAndRegionCanBeChosenOnceItIsReviewed(): void
    {
        $locales = self::translations()->locales();
        sort($locales);

        self::assertSame(['de-AT', 'de-CH', 'de-DE', 'en-AU', 'en-CA', 'en-GB', 'en-IE', 'en-NZ', 'en-US', 'es-419', 'es-AR', 'es-ES', 'es-MX', 'es-US', 'fr-BE', 'fr-CA', 'fr-CH', 'fr-FR', 'it-CH', 'it-IT', 'pt-BR', 'pt-PT'], $locales);
        $reviewed = Translations::fromDirectories([self::folder()])->locales();
        sort($reviewed);
        self::assertSame($locales, $reviewed, 'every one is reviewed, so offered without draft_languages');
    }

    public function testTextMessagesFitTheGsmAlphabet(): void
    {
        $translations = self::translations();
        $duration = new Message('{count, plural, one {# minute} other {# minutes}}', ['count' => 15]);
        foreach (['fr-FR', 'fr-CA', 'de-DE', 'de-CH', 'it-IT'] as $locale) {
            foreach ([
                '{code} is your code for {site}. It works for {duration}. Never share it.',
                '{code} is your code to reset your password for {site}. It works for {duration}. Never share it.',
                '{code} is your code to confirm a change on {site}. It works for {duration}. Never share it.',
                '{site}: a page is waiting for your review. Sign in to the admin panel to see it.',
            ] as $text) {
                $message = $translations->translate(new Message($text, ['code' => '123456', 'site' => 'Riverside Library', 'duration' => $duration]), [], $locale);
                self::assertSame([], array_values(array_diff(mb_str_split($message), mb_str_split(self::GSM))), $locale . ': ' . $message);
                self::assertLessThanOrEqual(160, mb_strlen($message), $message);
            }
        }
    }

    public function testEveryStarterPageIsThere(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(TemplatePaths::core() . '/page', 'page');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $links = array_fill_keys(StarterContent::SLUGS, '/x');
        foreach (['person', 'organization'] as $owner) {
            foreach (StarterContent::LOCALES as $locale) {
                foreach (array_diff(StarterContent::SLUGS, ['privacy']) as $slug) {
                    $html = $twig->render(StarterContent::TEMPLATES . $owner . '/' . $locale . '/' . $slug . '.html.twig', ['site_name' => 'Demo', 'owner_name' => 'Ada', 'site_url' => 'https://example.org', 'date' => '1', 'links' => $links]);
                    self::assertStringStartsWith('<p>', $html);
                    self::assertDoesNotMatchRegularExpression('/\{\{|\}\}|\{"/', $html);
                }
            }
        }
    }

    private static function translations(): Translations
    {
        return Translations::fromDirectories([self::folder()], drafts: true);
    }

    private static function folder(): string
    {
        return dirname(TemplatePaths::core()) . '/translations';
    }
}
