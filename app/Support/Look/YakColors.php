<?php

namespace App\Support\Look;

/**
 * Yak's own colors, light and dark, as console-ui and resources/css/app.css declare them. A look that fixes one side
 * writes them as plain values. A test holds them equal to the stylesheets.
 */
final class YakColors
{
    /** A CSS variable without its dashes: the light value and the dark value. */
    public const PAIRS = [
        'bg' => ['#fbfbfc', '#0f1011'],
        'sidebar' => ['#f5f6f8', '#141517'],
        'panel' => ['#ffffff', '#171819'],
        'panel-2' => ['#eef0f2', '#232427'],
        'border' => ['#ebecef', '#232428'],
        'border-strong' => ['#e0e1e6', '#303137'],
        'text' => ['#282a30', '#e6e7ea'],
        'text-2' => ['#62666d', '#9499a1'],
        'text-3' => ['#9598a1', '#62666e'],
        'accent' => ['#b45c35', '#d58f71'],
        'accent-soft' => ['rgba(180, 92, 53, 0.09)', 'rgba(213, 143, 113, 0.14)'],
        'accent-text' => ['#a8552f', '#d58f71'],
        'accent-ink' => ['#ffffff', '#101014'],
        'ok' => ['#3e8e38', '#6fbe68'],
        'ok-soft' => ['rgba(62, 142, 56, 0.11)', 'rgba(111, 190, 104, 0.14)'],
        'warn' => ['#d97a22', '#e8985a'],
        'warn-soft' => ['rgba(217, 122, 34, 0.13)', 'rgba(232, 152, 90, 0.15)'],
        'fail' => ['#c93f3b', '#e0655f'],
        'fail-soft' => ['rgba(201, 63, 59, 0.1)', 'rgba(224, 101, 95, 0.15)'],
        'info' => ['#3d7cb8', '#6fa6d8'],
        'info-soft' => ['rgba(61, 124, 184, 0.12)', 'rgba(111, 166, 216, 0.16)'],
        'idle' => ['#6c7b83', '#71828b'],
        'idle-soft' => ['rgba(108, 123, 131, 0.13)', 'rgba(113, 130, 139, 0.16)'],
        'merged' => ['#7a52b3', '#b294e0'],
        'merged-soft' => ['rgba(122, 82, 179, 0.11)', 'rgba(178, 148, 224, 0.16)'],
        'public' => ['#245f92', '#8fbde6'],
        'public-soft' => ['#e6eff7', '#1d2c3a'],
        'brand' => ['#4a6580', '#7f9cb4'],
        'brand-soft' => ['rgba(74, 101, 128, 0.12)', 'rgba(127, 156, 180, 0.16)'],
        'note-bg' => ['#fbf5e3', '#221f17'],
    ];

    /**
     * @param  'light'|'dark'  $side
     * @return array<string, string>
     */
    public static function side(string $side): array
    {
        return array_map(fn (array $pair): string => $pair[$side === 'dark' ? 1 : 0], self::PAIRS);
    }
}
