const isPlainObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && Object.getPrototypeOf(value) === Object.prototype;

/**
 * `next`, with each list and object in it that equals the one in the same place of `previous` replaced by that one. Data
 * that is built or loaded again keeps its identity where nothing changed, so a memoized component skips it.
 */
export function keepSame<T>(previous: unknown, next: T): T {
    if (Object.is(previous, next)) {
        return next;
    }

    if (Array.isArray(previous) && Array.isArray(next)) {
        const kept = next.map((value, index) => keepSame(previous[index], value));

        return (kept.length === previous.length && kept.every((value, index) => Object.is(value, previous[index])) ? previous : kept) as T;
    }

    if (isPlainObject(previous) && isPlainObject(next)) {
        const keys = Object.keys(next);
        const kept = Object.fromEntries(keys.map((key) => [key, keepSame(previous[key], next[key])]));

        return (keys.length === Object.keys(previous).length && keys.every((key) => key in previous && Object.is(kept[key], previous[key])) ? previous : kept) as T;
    }

    return next;
}
