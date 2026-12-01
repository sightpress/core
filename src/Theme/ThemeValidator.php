<?php

declare(strict_types=1);

namespace SightPress\Core\Theme;

use SightPress\Theme\Token\CodeTokens;
use SightPress\Theme\Token\ScrimTokens;

/**
 * Checks a theme can be used (WCAG 2.2 AA): every foreground / background pair it declares has enough contrast
 * (4.5:1 for text, 3:1 for interface colours) in light and dark mode, each with and without more contrast, and the
 * base font size is at least 16 px. A theme that declares no pairs fails, because nothing could be checked. Chart
 * colours are always checked, whether the theme lists them or not: chart lines and bars 3:1 and chart text 4.5:1 on
 * the background and the surface (AN-2); a theme without them fails. Block backgrounds editors can choose (ADR-0064)
 * are always checked too: text and links on `surface` and `muted`, and `on-accent` on `accent`, each falling back to
 * the colour core draws when the theme doesn't define it ({@see BLOCK_BACKGROUNDS}), and so is the text of a hero on
 * the theme's scrim, over any picture, and a theme's own code colours (core's palette is checked by its tests).
 *
 * Ratios are compared unrounded, so 4.49:1 never passes as 4.5:1; messages show them rounded down.
 */
final readonly class ThemeValidator
{
    public const float MINIMUM_FONT_PX = 16.0;

    /** Colours of chart lines and bars (AN-2): each needs 3:1 on the background and the surface. */
    public const array CHART_MARKS = ['chart-1', 'chart-2', 'chart-3', 'chart-4'];

    /** Colour of chart gridlines; decorative, so it has no contrast rule. */
    public const string CHART_GRID = 'chart-grid';

    /** Colour of the text in charts: 4.5:1 on the background and the surface. */
    public const string CHART_TEXT = 'chart-text';

    /**
     * Block background => [the colours core tries for it, in order; the text colours on it, each with fallbacks].
     * The same fallbacks are in core's block stylesheet ({@see \SightPress\Core\Theme\TokenStylesheet}).
     */
    public const array BLOCK_BACKGROUNDS = [
        'surface' => [['surface', 'background'], [['text'], ['link']]],
        'muted' => [['muted', 'surface', 'background'], [['text'], ['link']]],
        'accent' => [['accent', 'primary'], [['on-accent', 'on-primary']]],
    ];

    public function validate(Theme $theme): ThemeValidation
    {
        $issues = [];
        $checks = 0;
        if ($theme->contrast === []) {
            $issues[] = new ThemeIssue(
                'The theme declares no colour pairs under "contrast" in theme.json, so its contrast can\'t be checked. '
                . 'List each text and interface colour with the background it is used on.',
            );
        }

        $missing = array_values(array_filter(
            [...self::CHART_MARKS, self::CHART_GRID, self::CHART_TEXT],
            static fn (string $name): bool => $theme->tokens->color($name, ColorMode::Light) === null,
        ));
        if ($missing !== []) {
            $issues[] = new ThemeIssue(sprintf(
                'The theme has no chart colour%s "%s". Add %s to "colors.light" and "colors.dark" in theme.json: chart-1 to chart-4 for the lines and bars, chart-grid and chart-text.',
                count($missing) === 1 ? '' : 's',
                implode('", "', $missing),
                count($missing) === 1 ? 'it' : 'them',
            ));
        }
        $charts = [];
        foreach (['background', 'surface'] as $background) {
            foreach (self::CHART_MARKS as $mark) {
                $charts[] = new ContrastPair($mark, $background, ContrastUse::Ui);
            }
            $charts[] = new ContrastPair(self::CHART_TEXT, $background, ContrastUse::Text);
        }

        foreach (self::BLOCK_BACKGROUNDS as [$backgrounds, $texts]) {
            $background = self::defined($theme, $backgrounds);
            foreach ($texts as $text) {
                $foreground = self::defined($theme, $text);
                if ($background !== null && $foreground !== null) {
                    $charts[] = new ContrastPair($foreground, $background, ContrastUse::Text);
                }
            }
        }

        foreach ([CodeTokens::BACKGROUND, CodeTokens::HIGHLIGHT] as $background) {
            foreach ([CodeTokens::TEXT, ...CodeTokens::TOKENS] as $text) {
                if ($theme->tokens->color($background, ColorMode::Light) !== null && $theme->tokens->color($text, ColorMode::Light) !== null) {
                    $charts[] = new ContrastPair($text, $background, ContrastUse::Text);
                }
            }
        }

        $pairs = [];
        foreach ([...$theme->contrast, ...$charts] as $pair) {
            $pairs[$pair->foreground . '|' . $pair->background . '|' . $pair->use->name] ??= $pair;
        }

        foreach (ColorMode::cases() as $mode) {
            foreach ($pairs as $pair) {
                $foreground = $theme->tokens->color($pair->foreground, $mode);
                $background = $theme->tokens->color($pair->background, $mode);
                if ($foreground === null || $background === null) {
                    continue;
                }
                $checks++;
                $ratio = $foreground->contrastWith($background);
                if ($ratio < $pair->use->minimum()) {
                    $issues[] = new ThemeIssue(sprintf(
                        'In %s, %s "%s" (%s) on "%s" (%s) has a contrast of %s:1; it needs at least %s:1.',
                        $mode->label(),
                        $pair->use->label(),
                        $pair->foreground,
                        $foreground->hex,
                        $pair->background,
                        $background->hex,
                        self::ratio($ratio),
                        self::ratio($pair->use->minimum()),
                    ), $pair, $mode, $ratio);
                }
            }
        }

        [$scrimIssues, $scrimChecks] = self::scrim($theme);
        $issues = [...$issues, ...$scrimIssues];
        $checks += $scrimChecks;

        $size = (string) $theme->tokens->value('typography', 'size-base');
        $pixels = self::pixels($size);
        if ($pixels === null) {
            $issues[] = new ThemeIssue(sprintf(
                'The base font size "%s" can\'t be checked: write it in rem or px, for example 1.125rem.',
                $size,
            ));
        } elseif ($pixels < self::MINIMUM_FONT_PX) {
            $issues[] = new ThemeIssue(sprintf(
                'The base font size %s is %s px; it must be at least 16 px (1rem).',
                $size,
                rtrim(rtrim(number_format($pixels, 2, '.', ''), '0'), '.'),
            ));
        }

        return new ThemeValidation($theme, $issues, $checks);
    }

    /**
     * The text of a hero on the scrim over any picture: the lightest (white) and the darkest (black) there can be,
     * which are the worst two. A theme without a scrim of its own gets core's, which passes.
     *
     * @return array{list<ThemeIssue>, int<0, max>} the problems, and how many pairs were checked
     */
    private static function scrim(Theme $theme): array
    {
        $own = $theme->tokens->value('hero', ScrimTokens::OPACITY);
        if ($own === null && $theme->tokens->color(ScrimTokens::COLOR, ColorMode::Light) === null) {
            return [[], 0];
        }
        $opacity = $own === null ? ScrimTokens::DEFAULT_OPACITY : (float) $own;
        $issues = [];
        $checks = 0;
        foreach (ColorMode::cases() as $mode) {
            $scrim = $theme->tokens->color(ScrimTokens::COLOR, $mode) ?? Color::fromHex(ScrimTokens::DEFAULT_COLOR);
            $text = $theme->tokens->color(ScrimTokens::TEXT, $mode) ?? Color::fromHex(ScrimTokens::DEFAULT_TEXT);
            foreach (['#ffffff' => 'white', '#000000' => 'black'] as $picture => $name) {
                $checks++;
                $ratio = $text->contrastWith($scrim->over(Color::fromHex($picture), $opacity));
                if ($ratio < ContrastUse::Text->minimum()) {
                    $issues[] = new ThemeIssue(sprintf(
                        'In %s, text "%s" (%s) on the scrim (%s at %s) over a %s picture has a contrast of %s:1; it needs at least 4.50:1. Use a stronger scrim.',
                        $mode->label(),
                        ScrimTokens::TEXT,
                        $text->hex,
                        $scrim->hex,
                        $opacity,
                        $name,
                        self::ratio($ratio),
                    ), null, $mode, $ratio);
                }
            }
        }

        return [$issues, $checks];
    }

    /**
     * The first of the colours the theme defines.
     *
     * @param list<non-empty-string> $names
     *
     * @return non-empty-string|null
     */
    private static function defined(Theme $theme, array $names): ?string
    {
        foreach ($names as $name) {
            if ($theme->tokens->color($name, ColorMode::Light) !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The ratio rounded down to two decimals, so a failing ratio never looks like a passing one.
     */
    private static function ratio(float $ratio): string
    {
        return number_format(floor($ratio * 100) / 100, 2, '.', '');
    }

    private static function pixels(string $size): ?float
    {
        if (preg_match('/^(\d+(?:\.\d+)?|\.\d+)(rem|px)$/', trim($size), $match) !== 1) {
            return null;
        }

        return (float) $match[1] * ($match[2] === 'rem' ? 16 : 1);
    }
}
