/** The drawing in docs/brand/character/yak.js sets this when it is imported. */
type YakMood = { working?: boolean; fresh?: boolean; bad?: boolean; near?: boolean; asleep?: boolean };
type YakPose = Partial<Record<'capY' | 'capR' | 'lean' | 'squash' | 'hornL' | 'hornR' | 'armL' | 'armR' | 'lookX' | 'lookY' | 'smile', number>>;
type YakColour = 'slate' | 'cream' | 'rust' | 'sage' | 'peach' | 'ink' | 'paper' | 'gold' | 'red';
type YakVariation = { title: string; use: string; pose: YakPose; parts: { on: string; svg: string }[] };

declare class YakDrawing {
    static COLOURS: Record<YakColour, [light: string, base: string, deep: string]>;
    constructor(svg: SVGSVGElement, options?: { quiet?: boolean; still?: boolean });
    mood(mood: YakMood): void;
    pose(pose: YakPose): void;
    dress(parts?: YakVariation['parts']): void;
    play(name: 'breeze' | 'tap' | 'hop' | 'gulp' | 'shake'): void;
    advance(seconds: number): void;
    wake(): void;
    stop(): void;
}

declare var Yak: typeof YakDrawing;
/** Set by docs/brand/character/blowDry.js. */
declare var blowDry: (yak: YakDrawing) => void;
declare var YAK_VARIATIONS: Record<string, YakVariation>;
