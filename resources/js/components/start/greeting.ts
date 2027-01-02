type Visit = { name: string; /** The person, or their team, never started a thread. */ isFirst: boolean; /** No thread waits for the person. */ isClear: boolean };

const JOKES = ['Which yak are we shaving today?', "What's stuck in the snow?", 'Point at a mountain.', "I had hay. I'm ready."];

/**
 * What Yak says over the composer at home. Some moments have a line of their own. Otherwise the minute picks one, so the
 * next visit brings another.
 */
export function greeting(date: Date, { name, isFirst, isClear }: Visit): string {
    const [hour, weekday] = [date.getHours(), date.getDay()];

    if (isFirst) {
        return `Hi ${name}, I'm Yak.`;
    }
    if (date.getMonth() === 0 && date.getDate() === 1) {
        return `Happy new year, ${name}. First yak of ${date.getFullYear()}?`;
    }
    if (hour >= 23 || hour < 5) {
        return `Still up, ${name}?`;
    }

    const lines = [
        ...JOKES,
        ...(weekday === 1 && hour < 12 ? [`Monday, ${name}. Pick a hill.`] : []),
        ...(weekday === 5 && hour >= 12 ? ['One small one before the weekend?'] : []),
        ...(isClear ? [`Clear skies, ${name}.`] : []),
    ];

    return lines[date.getMinutes() % lines.length];
}
