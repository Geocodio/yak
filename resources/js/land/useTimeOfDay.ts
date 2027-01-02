import { useEffect, useState } from 'react';
import { msUntilNextTime, timeOfDay, type TimeOfDay } from './landShape';

/** The time of day on this device, also on a page that stays open, or comes back after a night asleep. */
export function useTimeOfDay(): TimeOfDay {
    const [time, setTime] = useState(() => timeOfDay(new Date()));

    useEffect(() => {
        let timer: number | undefined;
        const check = () => {
            window.clearTimeout(timer);
            setTime(timeOfDay(new Date()));
            timer = window.setTimeout(check, msUntilNextTime(new Date()) + 50);
        };
        check();
        document.addEventListener('visibilitychange', check);

        return () => {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', check);
        };
    }, []);

    return time;
}
