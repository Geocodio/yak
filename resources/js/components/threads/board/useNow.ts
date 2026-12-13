import { useEffect, useState } from 'react';

/** The time now, renewed while something runs. */
export function useNow(isRunning: boolean): number {
    const [now, setNow] = useState(Date.now);

    useEffect(() => {
        setNow(Date.now());

        if (!isRunning) {
            return;
        }

        const timer = window.setInterval(() => setNow(Date.now()), 15_000);

        return () => window.clearInterval(timer);
    }, [isRunning]);

    return now;
}
