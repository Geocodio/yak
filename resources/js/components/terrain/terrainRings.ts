import { ringPath } from '@/lib/contour';

/** The centre of the rings inside the band, in both axes. */
export const TERRAIN_CENTER = 70;

export type TerrainRing = { d: string; width: number; opacity: number };

/** The terrain of a waiting band: the start screen's rings, stretched wide and fading outward, every fifth one heavier. */
export function terrainRings(count = 26): TerrainRing[] {
    return Array.from({ length: count }, (_, index) => ({
        d: ringPath(52 + index * 22, 1.25, 0.8, TERRAIN_CENTER),
        width: index % 5 === 4 ? 1.6 : 0.9,
        opacity: Number((0.42 - index * 0.012).toFixed(3)),
    }));
}

/** The rings that rise at the centre, one per step: the "Thread started" peak growing as the setup goes. */
export function stepRings(count: number): string[] {
    return Array.from({ length: count }, (_, index) => ringPath(14 + index * 12, 1.1, 0.95, TERRAIN_CENTER));
}
