// Mirrors App\Http\Resources\LookData.

export type LookChoice = { theme: string; font: string; mode: 'system' | 'light' | 'dark' };

/** A look as finished values: what a page needs to show it. */
export type LookView = LookChoice & {
    /** The whole style block; empty when the look changes no variable. */
    css: string;
    /** The side that shows; null when the page follows the computer. */
    side: 'light' | 'dark' | null;
    themeColor: string | null;
};

export type LookPalette = { css: string; bg: string; side: 'light' | 'dark' };

export type LookParts = { palettes: Record<string, LookPalette>; fonts: Record<string, string> };

export type LookTheme = { id: string; label: string; line: string; group: string; swatches: { strip: string; accent: string }[] };

export type LookFontOption = { id: string; label: string; stack: string };

export type LookPageData = { saved: LookView; themes: LookTheme[]; fontOptions: LookFontOption[]; parts: LookParts };
