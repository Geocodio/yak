<?php

namespace App\Enums;

/**
 * The themes a person can pick, in the order the settings page shows them. A person's look stores the value only, so a
 * better palette reaches everybody who uses it. Yak has a light and a dark version; every other theme is one palette.
 * The command palette lists the same ids and labels in resources/js/look/look.ts.
 */
enum ThemePreset: string
{
    case Yak = 'yak';
    case Slate = 'slate';
    case Sand = 'sand';
    case Candy = 'candy';
    case ClearLight = 'clear-light';
    case Forest = 'forest';
    case Dusk = 'dusk';
    case Neon = 'neon';
    case Reef = 'reef';
    case Ember = 'ember';
    case Volt = 'volt';
    case Cosmos = 'cosmos';
    case ClearDark = 'clear-dark';

    /** Label, line under the label, background, accent, high contrast. */
    private const PALETTES = [
        'slate' => ['Slate', 'Cool gray and blue', '#f8fbff', '#2f6fb5', false],
        'sand' => ['Sand', 'Warm paper with teal', '#fefbf4', '#1f7a80', false],
        'candy' => ['Candy', 'Violet on soft pink', '#fefafb', '#7a35ff', false],
        'clear-light' => ['Clear light', 'High contrast', '#fbfbfc', '#1f5fd0', true],
        'forest' => ['Forest', 'Deep, calm green', '#0a120c', '#4c9874', false],
        'dusk' => ['Dusk', 'Soft violet', '#120d19', '#9a67dd', false],
        'neon' => ['Neon', 'Hot pink on purple', '#130827', '#ff2e97', false],
        'reef' => ['Reef', 'Coral on deep sea', '#021317', '#ff5a3c', false],
        'ember' => ['Ember', 'Orange on coal', '#200703', '#ff7a1a', false],
        'volt' => ['Volt', 'Lime on moss', '#0b1302', '#b4f51e', false],
        'cosmos' => ['Cosmos', 'Cyan on midnight', '#050d2b', '#17d4f2', false],
        'clear-dark' => ['Clear dark', 'High contrast', '#09090b', '#3f80f4', true],
    ];

    public function label(): string
    {
        return self::PALETTES[$this->value][0] ?? 'Yak';
    }

    public function line(): string
    {
        return self::PALETTES[$this->value][1] ?? 'The colors of today';
    }

    public function group(): string
    {
        return match ($this->side()) {
            'light' => 'Light',
            'dark' => 'Dark',
            default => 'Light and dark',
        };
    }

    /**
     * What the generator makes the palette from; null for Yak, which keeps its own colors.
     *
     * @return array{base: string, accent: string, contrast: 'normal'|'high'}|null
     */
    public function recipe(): ?array
    {
        $palette = self::PALETTES[$this->value] ?? null;

        return $palette === null ? null : ['base' => $palette[2], 'accent' => $palette[3], 'contrast' => $palette[4] ? 'high' : 'normal'];
    }

    /**
     * The one side of the palette; null for Yak, which has both.
     *
     * @return 'light'|'dark'|null
     */
    public function side(): ?string
    {
        return match ($this) {
            self::Yak => null,
            self::Slate, self::Sand, self::Candy, self::ClearLight => 'light',
            default => 'dark',
        };
    }
}
