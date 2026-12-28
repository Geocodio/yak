/** The drawing in docs/brand/character/yak.js sets this when it is imported. */
type YakMood = { working?: boolean; fresh?: boolean; bad?: boolean; near?: boolean; asleep?: boolean };

declare class YakDrawing {
    constructor(svg: SVGSVGElement, options?: { quiet?: boolean });
    mood(mood: YakMood): void;
    play(name: 'breeze' | 'tap' | 'hop' | 'gulp' | 'shake'): void;
    stop(): void;
}

declare var Yak: typeof YakDrawing;
