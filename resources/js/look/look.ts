import type { LookChoice, LookParts, LookView } from '../types/look.ts';

export const DEFAULT_LOOK: LookView = { theme: 'yak', font: 'plex', mode: 'system', css: '', side: null, themeColor: null };

/** The ids and labels of App\Enums\ThemePreset, for the command palette, which opens without the settings page's data. */
export const THEMES: [id: string, label: string][] = [
    ['yak', 'Yak'],
    ['slate', 'Slate'],
    ['sand', 'Sand'],
    ['candy', 'Candy'],
    ['clear-light', 'Clear light'],
    ['forest', 'Forest'],
    ['dusk', 'Dusk'],
    ['neon', 'Neon'],
    ['reef', 'Reef'],
    ['ember', 'Ember'],
    ['volt', 'Volt'],
    ['cosmos', 'Cosmos'],
    ['clear-dark', 'Clear dark'],
];

export function choiceOf({ theme, font, mode }: LookChoice): LookChoice {
    return { theme, font, mode };
}

export function isSameChoice(one: LookChoice, other: LookChoice): boolean {
    return one.theme === other.theme && one.font === other.font && one.mode === other.mode;
}

/** The parts of `to` that differ from `from`: a save changes only those. */
export function changedParts(from: LookChoice, to: LookChoice): Partial<LookChoice> {
    return Object.fromEntries(Object.entries(choiceOf(to)).filter(([key, value]) => from[key as keyof LookChoice] !== value));
}

/** A look on trial, put together from the server's finished values the way LookData::from does it. */
export function composeLook(choice: LookChoice, parts: LookParts): LookView {
    const palette = choice.theme === 'yak' ? (choice.mode === 'system' ? undefined : parts.palettes[`yak-${choice.mode}`]) : parts.palettes[choice.theme];
    const declarations = (palette?.css ?? '') + (parts.fonts[choice.font] ?? '');

    return { ...choiceOf(choice), css: declarations === '' ? '' : `html:root{${declarations}}`, side: palette?.side ?? null, themeColor: palette?.bg ?? null };
}
