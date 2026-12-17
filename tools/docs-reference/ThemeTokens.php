<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use SightPress\Core\Theme\ThemeColours;
use SightPress\Theme\Token\ChartTokens;
use SightPress\Theme\Token\CodeTokens;
use SightPress\Theme\Token\ColorTokens;
use SightPress\Theme\Token\ScrimTokens;
use SightPress\Theme\Token\TokenGroup;

/**
 * The design tokens of the theme contract (`theme-interface`): every colour a theme must or may define, the other
 * token groups with their CSS prefixes, and the values of the default theme.
 */
final readonly class ThemeTokens
{
    public function __construct(private string $defaultTheme)
    {
    }

    public function markdown(): string
    {
        $theme = $this->theme();
        $colors = is_array($theme['colors'] ?? null) ? $theme['colors'] : [];
        $light = self::map($colors['light'] ?? []);
        $dark = self::map($colors['dark'] ?? []);

        $colours = [];
        foreach (ColorTokens::REQUIRED as $name) {
            $colours[$name] = 'Required';
        }
        foreach (ChartTokens::COLORS as $name) {
            $colours[$name] = 'Required (charts)';
        }
        foreach (CodeTokens::COLORS as $name) {
            $colours[$name] = 'Optional: all of the code colours or none (code blocks)';
        }
        foreach (ScrimTokens::COLORS as $name) {
            $colours[$name] = sprintf('Optional: both or neither (text over a hero picture); without them %s and %s', ScrimTokens::DEFAULT_COLOR, ScrimTokens::DEFAULT_TEXT);
        }
        foreach (array_keys($light) as $name) {
            $colours[$name] ??= 'Optional (used by the default theme)';
        }

        $rows = [];
        foreach ($colours as $name => $status) {
            $rows[] = [
                Html::code('--color-' . $name),
                Html::text($status),
                isset($light[$name]) ? Html::code($light[$name]) . ' / ' . Html::code($dark[$name] ?? $light[$name]) : '',
                in_array($name, ThemeColours::EDITABLE, true) ? 'Yes' : 'No',
            ];
        }
        $html = Html::table(
            'Colour tokens (theme.json colors.light and colors.dark)',
            ['CSS custom property', 'Required', 'Default theme, light / dark', 'Website admins can change it'],
            $rows,
            ['', '', 'Not set', ''],
        ) . "\n";

        $rows = [];
        foreach (TokenGroup::cases() as $group) {
            $tokens = self::map($theme[$group->value] ?? []);
            $values = [];
            foreach ($tokens as $name => $value) {
                $values[] = Html::code('--' . $group->cssPrefix() . '-' . $name) . ': ' . Html::code($value);
            }
            $notes = [];
            if ($group->requiredTokens() !== []) {
                $notes[] = 'Required: ' . implode(', ', array_map(static fn (string $token): string => '`' . $token . '`', $group->requiredTokens())) . '.';
            }
            if ($group === TokenGroup::Typography) {
                $notes[] = sprintf('`%s`, when set, must end with `monospace`.', CodeTokens::FONT);
            }
            if ($group === TokenGroup::Hero) {
                $notes[] = sprintf('`%s` is from 0 to 1 (default %s).', ScrimTokens::OPACITY, ScrimTokens::DEFAULT_OPACITY);
            }
            $rows[] = [
                Html::code($group->value),
                Html::code('--' . $group->cssPrefix() . '-*'),
                Html::text(implode(' ', $notes)),
                Html::items($values),
            ];
        }
        $html .= Html::table(
            'Other token groups',
            ['Group in theme.json', 'CSS custom properties', 'Rules', 'Default theme'],
            $rows,
            ['', '', 'Any names', 'Not set'],
        ) . "\n";

        return $html . sprintf(
            "<p>A theme lists 1 to %d chart colours in <code>chart.series</code> (by default %s).</p>\n",
            ChartTokens::MAX_SERIES,
            implode(', ', array_map(Html::code(...), ChartTokens::MARKS)),
        );
    }

    /**
     * @return array<mixed>
     */
    private function theme(): array
    {
        $json = json_decode((string) @file_get_contents($this->defaultTheme . '/theme.json'), true);
        if (!is_array($json)) {
            throw new ReferenceException(sprintf('Could not read %s/theme.json.', $this->defaultTheme));
        }

        return $json;
    }

    /**
     * @return array<string, string>
     */
    private static function map(mixed $values): array
    {
        $map = [];
        foreach (is_array($values) ? $values : [] as $name => $value) {
            if (is_scalar($value)) {
                $map[(string) $name] = (string) $value;
            }
        }

        return $map;
    }
}
