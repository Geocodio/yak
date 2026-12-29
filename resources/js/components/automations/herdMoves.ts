import type { YakKind } from './herd';

/** What each yak of the herd wears. `plain` and `sleep` wear nothing. */
export const OUTFITS: Record<YakKind, string | null> = { health: 'hard-hat', campaigns: 'hiker', user: 'vr', reliability: 'lifebuoy', team: 'megaphone', yak: 'half-shaved', plain: null, sleep: null };

type Move = { /** The hop of the character ends in a wave, so the pose has to hold the arms down. */ hop?: true; /** Seconds from the start, and how the pose differs from the outfit's own. */ beats: [at: number, pose: YakPose][]; length: number };

/** The one move of each yak. After it, the yak goes back to the pose of its outfit. */
export const MOVES: Record<YakKind, Move> = {
    health: { hop: true, beats: [], length: 2 },
    campaigns: { beats: [0, 0.3, 0.6, 0.9, 1.2, 1.5].map((at, index) => [at, { lean: index % 2 ? 6 : -5, squash: index % 2 ? 1.05 : 0.96, armR: index % 2 ? 78 : 64, armL: index % 2 ? 4 : 34 }]), length: 2.4 },
    user: { beats: [[0, { lean: 5, capR: 5, armR: 88, armL: 20 }], [0.5, { lean: 5, capR: 5, armR: 62 }], [0.75, { lean: 5, capR: 5, armR: 92 }], [1.25, { lean: -6, capR: -6, armL: 96, armR: 20 }], [1.7, { lean: -6, capR: -6, armL: 70, armR: 20 }]], length: 2.8 },
    reliability: { beats: [0, 0.28, 0.56, 0.84, 1.12, 1.4].map((at, index) => [at, { lean: index % 2 ? 7 : -7, capR: index % 2 ? -4 : 4, armL: 52, armR: 52 }]), length: 2.4 },
    team: { beats: [0, 0.55, 1.1].flatMap((at): [number, YakPose][] => [[at, { squash: 1.12, armL: 70 }], [at + 0.18, { squash: 0.88, armL: 88, lean: -6, smile: 0 }]]), length: 2.3 },
    yak: { beats: [[0, { armR: 128, lean: 2 }], [0.45, { armR: 92, lean: 3 }], [0.9, { armR: 128, lean: 2 }], [1.35, { armR: 92, lean: 3 }]], length: 2.4 },
    plain: { hop: true, beats: [[0, { armL: 0, armR: 0 }]], length: 2.4 },
    sleep: { beats: [], length: 7.2 },
};
