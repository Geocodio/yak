export type IconTone = 'accent' | 'info' | 'merged' | 'ok';

const TONES: IconTone[] = ['accent', 'info', 'merged', 'ok'];

/** The colour of a feature's icon tile: a hash of its slug, so an entry keeps its colour from one visit to the next. */
export function iconTone(slug: string): IconTone {
    let hash = 0;

    for (const character of slug) {
        hash = (hash * 31 + character.charCodeAt(0)) >>> 0;
    }

    return TONES[hash % TONES.length];
}
