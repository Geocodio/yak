<?php

namespace App\Support\Look;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Makes the colors of a one-palette theme from a background, an accent and a contrast level. It works in OKLCH: the hue
 * is kept and the lightness moves until the color is readable on every surface. This is the only generator: the browser
 * gets finished values.
 */
final class ThemeGenerator
{
    /** Part of the cache key: raise it when the output changes. */
    public const VERSION = 1;

    /** Each surface as a step from the background: lightness and how much of the color it takes. */
    private const STEPS = [
        'light' => ['bg' => [0, 1], 'sidebar' => [-0.016, 1.9], 'panel' => [0.012, 0.35], 'panel-2' => [-0.035, 1.9], 'border' => [-0.048, 1.9], 'border-strong' => [-0.08, 1.9]],
        'dark' => ['bg' => [0, 1], 'sidebar' => [0.024, 1], 'panel' => [0.038, 1], 'panel-2' => [0.086, 1], 'border' => [0.09, 1], 'border-strong' => [0.143, 1]],
    ];

    /** The backgrounds a theme may have. A color between the two ranges moves to the nearer end. */
    private const RANGE = ['light' => [0.86, 1], 'dark' => [0, 0.34]];

    private const TARGET = [
        'soft' => ['text' => 7, 'text-2' => 4.5, 'text-3' => 3],
        'normal' => ['text' => 10, 'text-2' => 4.5, 'text-3' => 3],
        'high' => ['text' => 13, 'text-2' => 7, 'text-3' => 4.5],
    ];

    /** Where each text color starts to search: the normal value and the one for soft contrast. */
    private const START = [
        'light' => ['text' => [0.285, 0.36], 'text-2' => [0.51, 0.55], 'text-3' => [0.68, 0.7]],
        'dark' => ['text' => [0.925, 0.84], 'text-2' => [0.68, 0.66], 'text-3' => [0.5, 0.48]],
    ];

    /** Light color, dark color, light tint, dark tint. */
    private const STATUS = [
        'ok' => ['#3e8e38', '#6fbe68', 0.11, 0.14],
        'warn' => ['#d97a22', '#e8985a', 0.13, 0.15],
        'fail' => ['#c93f3b', '#e0655f', 0.1, 0.15],
        'info' => ['#3d7cb8', '#6fa6d8', 0.12, 0.16],
        'idle' => ['#6c7b83', '#71828b', 0.13, 0.16],
        'merged' => ['#7a52b3', '#b294e0', 0.11, 0.16],
        'public' => ['#245f92', '#8fbde6', 0.1, 0.16],
        'brand' => ['#4a6580', '#7f9cb4', 0.12, 0.16],
    ];

    /**
     * @param  'soft'|'normal'|'high'  $contrast
     * @return array<string, string> a CSS variable name without its dashes, and its value
     */
    public function generate(string $base, string $accent, string $contrast = 'normal'): array
    {
        return Cache::rememberForever(
            'look-theme:' . self::VERSION . ":{$base}:{$accent}:{$contrast}",
            fn (): array => $this->compute($base, $accent, $contrast),
        );
    }

    /**
     * @param  'soft'|'normal'|'high'  $contrast
     * @return array<string, string>
     */
    public function compute(string $base, string $accent, string $contrast = 'normal'): array
    {
        $side = $this->sideOf($base);
        $isDark = $side === 'dark';
        $direction = $isDark ? 1 : -1;
        [$pickedLightness, $baseChroma, $baseHue] = $this->toLch($base);
        [$accentLightness, $accentChroma, $accentHue] = $this->toLch($accent);
        $baseLightness = $this->clamp($pickedLightness, ...self::RANGE[$side]);
        $tint = min($baseChroma, 0.12);
        $colors = [];

        foreach (self::STEPS[$side] as $name => [$step, $share]) {
            $more = $contrast === 'high' && str_starts_with($name, 'border') ? $direction * 0.09 : 0;
            $colors[$name] = $this->color($baseLightness + $step + $more, min($tint * $share, max($tint, 0.03)), $baseHue);
        }

        $surfaces = [$colors['bg'], $colors['sidebar'], $colors['panel'], $colors['panel-2']];
        $readsOnAll = fn (float $minimum): Closure => fn (string $hex): bool => array_all($surfaces, fn (string $surface): bool => $this->contrast($hex, $surface) >= $minimum);

        foreach (['text', 'text-2', 'text-3'] as $name) {
            $colors[$name] = $this->until(self::START[$side][$name][$contrast === 'soft' ? 1 : 0], min($tint, 0.05) * 0.3 + 0.004, $baseHue, $direction, $readsOnAll(self::TARGET[$contrast][$name]));
        }

        $ink = $isDark ? '#101014' : '#ffffff';
        $colors['accent'] = $this->until($isDark ? max($accentLightness, 0.62) : $accentLightness, $accentChroma, $accentHue, $direction, fn (string $hex): bool => $this->contrast($hex, $ink) >= 4.5 && $readsOnAll(3)($hex));

        $softAlpha = $isDark ? 0.14 : 0.09;
        $colors['accent-soft'] = $this->rgba($colors['accent'], $softAlpha);
        $colors['accent-text'] = $this->until($this->toLch($colors['accent'])[0], $accentChroma, $accentHue, $direction, fn (string $hex): bool => $readsOnAll($contrast === 'high' ? 7 : 4.5)($hex)
            && array_all($surfaces, fn (string $surface): bool => $this->contrast($hex, $this->over($colors['accent'], $softAlpha, $surface)) >= 4.5));
        $colors['accent-ink'] = $ink;

        foreach (self::STATUS as $name => [$light, $dark, $lightAlpha, $darkAlpha]) {
            [$lightness, $chroma, $hue] = $this->toLch($isDark ? $dark : $light);
            $alpha = $isDark ? $darkAlpha : $lightAlpha;

            // The active entry of the navigation takes the hue of a colored base. The mark itself has its own colors.
            if ($name === 'brand' && $tint > 0.008) {
                $hue = $baseHue;
                $chroma = min(0.05 + $tint * 0.9, 0.12);
            }

            $colors[$name] = $this->until($lightness, $chroma, $hue, $direction, fn (string $hex): bool => $readsOnAll(4.5)($hex)
                && array_all($surfaces, fn (string $surface): bool => $this->contrast($hex, $this->over($hex, $alpha, $surface)) >= 4.5)
                && $this->contrast($hex, $ink) >= 4.5);
            $colors["{$name}-soft"] = $this->rgba($colors[$name], $alpha);
        }

        $colors['note-bg'] = $isDark ? $this->color(0.24, 0.018, 1.6) : $this->color(0.97, 0.026, 1.6);

        return $colors;
    }

    /** @return 'light'|'dark' */
    public function sideOf(string $base): string
    {
        return $this->toLch($base)[0] >= 0.6 ? 'light' : 'dark';
    }

    public function contrast(string $first, string $second): float
    {
        $one = $this->luminance($first);
        $other = $this->luminance($second);

        return (max($one, $other) + 0.05) / (min($one, $other) + 0.05);
    }

    /** The color that shows when `$top` at this opacity lies on `$under`. */
    public function over(string $top, float $alpha, string $under): string
    {
        $below = $this->parse($under);

        return $this->toHex(array_map(fn (float $channel, int $index): float => $channel * $alpha + $below[$index] * (1 - $alpha), $this->parse($top), [0, 1, 2]));
    }

    /**
     * @return array{float, float, float} lightness, chroma and hue in OKLCH
     */
    public function toLch(string $hex): array
    {
        [$red, $green, $blue] = array_map($this->toLinear(...), $this->parse($hex));
        $long = $this->cubeRoot(0.4122214708 * $red + 0.5363325363 * $green + 0.0514459929 * $blue);
        $medium = $this->cubeRoot(0.2119034982 * $red + 0.6806995451 * $green + 0.1073969566 * $blue);
        $short = $this->cubeRoot(0.0883024619 * $red + 0.2817188376 * $green + 0.6299787005 * $blue);
        $lightness = 0.2104542553 * $long + 0.793617785 * $medium - 0.0040720468 * $short;
        $a = 1.9779984951 * $long - 2.428592205 * $medium + 0.4505937099 * $short;
        $b = 0.0259040371 * $long + 0.7827717662 * $medium - 0.808675766 * $short;

        return [$lightness, hypot($a, $b), atan2($b, $a)];
    }

    /** The color inside sRGB with this lightness and hue: chroma gives way first. */
    private function color(float $lightness, float $chroma, float $hue): string
    {
        $lightness = $this->clamp($lightness, 0, 1);

        for ($reduced = $chroma; ; $reduced -= 0.004) {
            $channels = $this->linearRgb($lightness, max($reduced, 0), $hue);

            if ($reduced <= 0 || array_all($channels, fn (float $channel): bool => $channel >= -0.0005 && $channel <= 1.0005)) {
                return $this->toHex(array_map(fn (float $channel): float => $this->toGamma($this->clamp($channel, 0, 1)), $channels));
            }
        }
    }

    /**
     * Moves lightness one step at a time, away from the surfaces, until the test passes.
     *
     * @param  Closure(string): bool  $passes
     */
    private function until(float $lightness, float $chroma, float $hue, int $direction, Closure $passes): string
    {
        for ($step = $lightness; $step >= 0 && $step <= 1; $step += $direction * 0.005) {
            $hex = $this->color($step, $chroma, $hue);

            if ($passes($hex)) {
                return $hex;
            }
        }

        return $direction < 0 ? '#000000' : '#ffffff';
    }

    /**
     * @return array{float, float, float}
     */
    private function linearRgb(float $lightness, float $chroma, float $hue): array
    {
        $a = $chroma * cos($hue);
        $b = $chroma * sin($hue);
        $long = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $medium = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $short = ($lightness - 0.0894841775 * $a - 1.291485548 * $b) ** 3;

        return [
            4.0767416621 * $long - 3.3077115913 * $medium + 0.2309699292 * $short,
            -1.2684380046 * $long + 2.6097574011 * $medium - 0.3413193965 * $short,
            -0.0041960863 * $long - 0.7034186147 * $medium + 1.707614701 * $short,
        ];
    }

    private function luminance(string $hex): float
    {
        [$red, $green, $blue] = array_map($this->toLinear(...), $this->parse($hex));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    /**
     * @return array{float, float, float}
     */
    private function parse(string $hex): array
    {
        $number = (int) hexdec(substr($hex, 1));

        return [($number >> 16) / 255, (($number >> 8) & 255) / 255, ($number & 255) / 255];
    }

    /**
     * @param  array<int, float>  $channels
     */
    private function toHex(array $channels): string
    {
        return '#' . implode('', array_map(fn (float $channel): string => sprintf('%02x', $this->byte($this->clamp($channel, 0, 1))), $channels));
    }

    private function rgba(string $hex, float $alpha): string
    {
        [$red, $green, $blue] = array_map($this->byte(...), $this->parse($hex));

        return "rgba({$red}, {$green}, {$blue}, {$alpha})";
    }

    /** Halves round up, as in the reference. */
    private function byte(float $channel): int
    {
        return (int) floor($channel * 255 + 0.5);
    }

    private function toLinear(float $channel): float
    {
        return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }

    private function toGamma(float $channel): float
    {
        return $channel <= 0.0031308 ? $channel * 12.92 : 1.055 * $channel ** (1 / 2.4) - 0.055;
    }

    /** PHP has no cube root. One Newton step brings `** (1 / 3)` to the precision of the reference. */
    private function cubeRoot(float $number): float
    {
        if ($number <= 0) {
            return 0;
        }

        $root = $number ** (1 / 3);

        return $root - ($root ** 3 - $number) / (3 * $root ** 2);
    }

    private function clamp(float $number, float $minimum, float $maximum): float
    {
        return min($maximum, max($minimum, $number));
    }
}
