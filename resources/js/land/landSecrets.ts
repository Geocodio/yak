import type { TimeOfDay } from './landShape.ts';

/** How many clicks take all the hair off the yak: five tufts, then the coat. */
export const SHAVED = 6;

export type LandSecrets = { hasFireworks: boolean; hasSnow: boolean; hasHat: boolean; yeti: 'plain' | 'pumpkin' | null };

/** What hides in the mountains at this moment. `installedOn` is the day this Yak was set up, as YYYY-MM-DD. */
export function secretsAt(date: Date, time: TimeOfDay, installedOn: string | null): LandSecrets {
    const [month, day] = [date.getMonth() + 1, date.getDate()];
    const isHalloween = month === 10 && day === 31;
    const [year, installedMonth, installedDay] = (installedOn ?? '').split('-').map(Number);

    return {
        hasFireworks: month === 1 && day === 1,
        hasSnow: month === 12,
        hasHat: date.getFullYear() > year && month === installedMonth && day === installedDay,
        // A rare guest: one visit in six, and every one on Halloween.
        yeti: time !== 'night' ? null : isHalloween ? 'pumpkin' : date.getMinutes() % 6 === 0 ? 'plain' : null,
    };
}
