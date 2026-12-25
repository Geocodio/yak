<?php

namespace App\Http\Resources;

use App\DataTransferObjects\Look;
use App\Enums\LookFont;
use App\Enums\LookMode;
use App\Enums\ThemePreset;
use App\Support\Look\ThemeGenerator;
use App\Support\Look\YakColors;

/**
 * A look as finished values for a page. Mirrors resources/js/look/look.ts, which puts a look on trial together from the
 * same palettes and fonts. Everything in the CSS is a computed color or a fixed font name, never text from a person.
 */
final class LookData
{
    /**
     * @return array{theme: string, font: string, mode: string, css: string, side: 'light'|'dark'|null, themeColor: string|null}
     */
    public static function from(Look $look): array
    {
        $palette = match (true) {
            $look->theme !== ThemePreset::Yak => self::palette($look->theme),
            $look->mode !== LookMode::System => self::yakPalette($look->mode === LookMode::Dark ? 'dark' : 'light'),
            default => null,
        };
        $declarations = ($palette['css'] ?? '') . self::fontCss($look->font);

        return [
            ...$look->toArray(),
            'css' => $declarations === '' ? '' : "html:root{{$declarations}}",
            'side' => $look->side(),
            'themeColor' => $palette['bg'] ?? null,
        ];
    }

    /**
     * What the settings page needs to show every theme and to try one without a request.
     *
     * @return array{
     *     themes: list<array{id: string, label: string, line: string, group: string, swatches: list<array{strip: string, accent: string}>}>,
     *     fontOptions: list<array{id: string, label: string, stack: string}>,
     *     parts: array{palettes: array<string, array{css: string, bg: string, side: 'light'|'dark'}>, fonts: array<string, string>},
     * }
     */
    public static function options(): array
    {
        $palettes = ['yak-light' => self::yakPalette('light'), 'yak-dark' => self::yakPalette('dark')];
        $themes = [];

        foreach (ThemePreset::cases() as $preset) {
            if ($preset === ThemePreset::Yak) {
                $colors = [YakColors::side('light'), YakColors::side('dark')];
            } else {
                $palettes[$preset->value] = self::palette($preset);
                $colors = [self::colors($preset)];
            }

            $themes[] = [
                'id' => $preset->value,
                'label' => $preset->label(),
                'line' => $preset->line(),
                'group' => $preset->group(),
                'swatches' => array_map(fn (array $set): array => ['strip' => $set['panel-2'], 'accent' => $set['accent']], $colors),
            ];
        }

        return [
            'themes' => $themes,
            'fontOptions' => array_map(fn (LookFont $font): array => [
                'id' => $font->value,
                'label' => $font->label(),
                'stack' => $font->stacks()['sans'] ?? "'IBM Plex Sans', ui-sans-serif, sans-serif",
            ], LookFont::cases()),
            'parts' => [
                'palettes' => $palettes,
                'fonts' => array_combine(array_column(LookFont::cases(), 'value'), array_map(self::fontCss(...), LookFont::cases())),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function colors(ThemePreset $preset): array
    {
        $recipe = $preset->recipe() ?? throw new \LogicException('Yak has its own colors.');

        return app(ThemeGenerator::class)->generate($recipe['base'], $recipe['accent'], $recipe['contrast']);
    }

    /**
     * @return array{css: string, bg: string, side: 'light'|'dark'}
     */
    private static function palette(ThemePreset $preset): array
    {
        $colors = self::colors($preset);

        // Yak's loading bar keeps its rust; another theme paints it in its accent.
        return ['css' => self::declarations($colors) . '--loading-bar:var(--accent);', 'bg' => $colors['bg'], 'side' => $preset->side() ?? 'light'];
    }

    /**
     * @param  'light'|'dark'  $side
     * @return array{css: string, bg: string, side: 'light'|'dark'}
     */
    private static function yakPalette(string $side): array
    {
        $colors = YakColors::side($side);

        return ['css' => self::declarations($colors), 'bg' => $colors['bg'], 'side' => $side];
    }

    /**
     * @param  array<string, string>  $colors
     */
    private static function declarations(array $colors): string
    {
        return implode('', array_map(fn (string $name, string $value): string => "--{$name}:{$value};", array_keys($colors), $colors));
    }

    private static function fontCss(LookFont $font): string
    {
        $stacks = $font->stacks();

        return $stacks === null ? '' : "--font-sans:{$stacks['sans']};--font-mono:{$stacks['mono']};";
    }
}
