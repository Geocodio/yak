<?php

use App\Enums\ThemePreset;
use App\Support\Look\ThemeGenerator;
use App\Support\Look\YakColors;

/*
 * tests/Fixtures/look/presets.json is the output of the approved reference generator for the twelve generated presets.
 */
function referencePalettes(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../../Fixtures/look/presets.json'), true);
}

/** @return list<ThemePreset> */
function generatedPresets(): array
{
    return array_values(array_filter(ThemePreset::cases(), fn (ThemePreset $preset): bool => $preset->recipe() !== null));
}

it('makes every preset exactly as the reference does', function (): void {
    $generator = new ThemeGenerator;
    $expected = referencePalettes();

    expect(array_map(fn (ThemePreset $preset): string => $preset->value, generatedPresets()))->toBe(array_keys($expected));

    foreach (generatedPresets() as $preset) {
        expect($generator->compute(...$preset->recipe()))->toEqual($expected[$preset->value], $preset->value)
            ->and($generator->sideOf($preset->recipe()['base']))->toBe($preset->side(), $preset->value);
    }
});

it('reaches the contrast targets for hard backgrounds and accents at every contrast level', function (): void {
    $generator = new ThemeGenerator;
    // The extremes of lightness and hue, and colors that only one rule of the generator brings to its target.
    $inputs = [
        ['#000000', '#0000ff', 'soft'], ['#000000', '#0000ff', 'high'], ['#ffffff', '#ffff00', 'soft'], ['#ffffff', '#ffff00', 'high'],
        ['#808080', '#808080', 'normal'], ['#9a9a9a', '#00ff00', 'high'], ['#555555', '#ff0000', 'normal'], ['#ff0000', '#000000', 'normal'],
        ['#00ff00', '#ffffff', 'soft'], ['#0000ff', '#00ff00', 'high'], ['#3b9643', '#6cd0d3', 'normal'], ['#b86ada', '#12b388', 'normal'],
        ['#c3e8fa', '#1cfc06', 'normal'], ['#f12909', '#c1badd', 'soft'],
    ];
    $targets = ['soft' => ['text' => 7, 'text-2' => 4.5, 'text-3' => 3], 'normal' => ['text' => 10, 'text-2' => 4.5, 'text-3' => 3], 'high' => ['text' => 13, 'text-2' => 7, 'text-3' => 4.5]];
    $failures = [];

    foreach ($inputs as [$base, $accent, $level]) {
        $colors = $generator->compute($base, $accent, $level);
        $surfaces = [$colors['bg'], $colors['sidebar'], $colors['panel'], $colors['panel-2']];
        $softAlpha = $generator->sideOf($base) === 'dark' ? 0.14 : 0.09;
        $lowest = fn (string $color): float => min(array_map(fn (string $surface): float => $generator->contrast($color, $surface), $surfaces));
        $lowestOnTint = fn (string $color, string $tint, float $alpha): float => min(array_map(fn (string $surface): float => $generator->contrast($color, $generator->over($tint, $alpha, $surface)), $surfaces));
        $check = function (string $name, float $reached, float $wanted) use (&$failures, $base, $accent, $level): void {
            if ($reached < $wanted) {
                $failures[] = "{$base} {$accent} {$level}: {$name} " . round($reached, 2) . " < {$wanted}";
            }
        };

        // A background of middle lightness cannot carry the main text at its target: not even black or white does.
        $lightness = $generator->toLch($base)[0];
        if ($lightness >= 0.9 || $lightness <= 0.22) {
            $check('text', $lowest($colors['text']), $targets[$level]['text']);
        }
        $check('text-2', $lowest($colors['text-2']), $targets[$level]['text-2']);
        $check('text-3', $lowest($colors['text-3']), $targets[$level]['text-3']);
        $check('accent', $lowest($colors['accent']), 3);
        $check('accent-ink', $generator->contrast($colors['accent'], $colors['accent-ink']), 4.5);
        $check('accent-text', $lowest($colors['accent-text']), $level === 'high' ? 7 : 4.5);
        $check('accent-text on its tint', $lowestOnTint($colors['accent-text'], $colors['accent'], $softAlpha), 4.5);

        foreach (['ok', 'warn', 'fail', 'info', 'idle', 'merged', 'public', 'brand'] as $status) {
            $alpha = (float) rtrim(explode(', ', $colors["{$status}-soft"])[3], ')');
            $check($status, $lowest($colors[$status]), 4.5);
            $check("{$status} with ink", $generator->contrast($colors[$status], $colors['accent-ink']), 4.5);
            $check("{$status} on its tint", $lowestOnTint($colors[$status], $colors[$status], $alpha), 4.5);
        }
    }

    expect($failures)->toBe([]);
});

it('keeps added and removed diff lines apart in every preset', function (): void {
    $generator = new ThemeGenerator;
    $line = function (array $colors, string $status) use ($generator): array {
        [$lightness, $chroma, $hue] = $generator->toLch($generator->over($colors[$status], (float) rtrim(explode(', ', $colors["{$status}-soft"])[3], ')'), $colors['panel']));

        return [$lightness, $chroma * cos($hue), $chroma * sin($hue)];
    };

    // A diff line is a tint on the panel that holds the file.
    foreach (referencePalettes() as $preset => $colors) {
        $distance = sqrt(array_sum(array_map(fn (float $added, float $removed): float => ($added - $removed) ** 2, $line($colors, 'ok'), $line($colors, 'fail'))));

        expect($distance)->toBeGreaterThanOrEqual(0.027, $preset);
    }
});

it('keeps the same Yak colors as the stylesheets', function (): void {
    $root = __DIR__ . '/../../..';
    $declared = [];

    // The app stylesheet comes second, as it does in the browser.
    foreach (["{$root}/node_modules/@geocodio/console-ui/styles/tokens.css", "{$root}/resources/css/app.css"] as $stylesheet) {
        preg_match_all('/--([\w-]+):\s*light-dark\((rgba\([^)]*\)|#[0-9a-f]+),\s*(rgba\([^)]*\)|#[0-9a-f]+)\)/i', file_get_contents($stylesheet), $matches, PREG_SET_ORDER);

        foreach ($matches as [, $name, $light, $dark]) {
            $declared[$name] = [$light, $dark];
        }
    }

    expect(array_intersect_key($declared, YakColors::PAIRS))->toEqual(YakColors::PAIRS)
        ->and(array_keys(YakColors::PAIRS))->toEqualCanonicalizing(array_keys(referencePalettes()['slate']));
});

it('offers the same themes in the command palette', function (): void {
    preg_match_all("/\['([a-z-]+)', '([A-Za-z ]+)'\]/", file_get_contents(__DIR__ . '/../../../resources/js/look/look.ts'), $matches, PREG_SET_ORDER);

    expect(array_map(fn (array $match): array => [$match[1], $match[2]], $matches))
        ->toBe(array_map(fn (ThemePreset $preset): array => [$preset->value, $preset->label()], ThemePreset::cases()));
});
