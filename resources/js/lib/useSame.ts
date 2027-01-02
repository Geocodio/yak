import { useCallback, useRef } from 'react';
import { keepSame } from './keepSame';

/** `value` with the identity it had in the last render wherever its content is the same. */
export function useSame<T>(value: T): T {
    const last = useRef(value);
    last.current = keepSame(last.current, value);

    return last.current;
}

/** A callback that never changes and runs the newest `callback`, so passing it on does not draw a memoized row again. Undefined stays undefined. */
export function useSameCallback<Arguments extends unknown[], Result>(callback: ((...args: Arguments) => Result) | undefined): ((...args: Arguments) => Result | undefined) | undefined {
    const latest = useRef(callback);
    latest.current = callback;
    const same = useCallback((...args: Arguments) => latest.current?.(...args), []);

    return callback === undefined ? undefined : same;
}
