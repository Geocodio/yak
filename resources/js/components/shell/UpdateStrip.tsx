import { usePage } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { formatAgoLong } from '@/lib/format';
import { yakUpdate } from '@/routes';
import type { SharedProps } from '@/types/shared';

const CHECK_MS = 30_000;
const CLOCK_MS = 30_000;

/** The update the server reports now: the page's own prop, kept fresh by a light check while the tab is visible. */
function useYakUpdate(): SharedProps['yakUpdate'] {
    const { yakUpdate: fromPage } = usePage<SharedProps>().props;
    const [update, setUpdate] = useState(fromPage);

    useEffect(() => setUpdate(fromPage), [fromPage]);

    useEffect(() => {
        const check = async () => {
            if (document.visibilityState !== 'visible') {
                return;
            }

            try {
                const response = await fetch(yakUpdate.url(), { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(5000) });

                if (response.ok) {
                    setUpdate(((await response.json()) as { update: SharedProps['yakUpdate'] }).update);
                }
            } catch {
                // The server may be restarting for the update itself; the strip stays as it was.
            }
        };
        const timer = setInterval(check, CHECK_MS);
        document.addEventListener('visibilitychange', check);

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', check);
        };
    }, []);

    return update;
}

/** A thin strip above the app while a Yak update holds new work back. */
export function UpdateStrip() {
    const update = useYakUpdate();
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (update == null) {
            return undefined;
        }

        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), CLOCK_MS);

        return () => clearInterval(timer);
    }, [update]);

    if (update == null) {
        return null;
    }

    return (
        <div role="status" className="flex flex-wrap items-center gap-x-3 gap-y-0.5 border-b border-hair bg-warn-soft px-3.5 py-1.5 text-[12.5px] max-lg:pl-12" data-testid="update-strip">
            <span className="flex items-center gap-1.5 font-medium text-warn">
                <Loader2 size={13} className="shrink-0 animate-spin motion-reduce:animate-none" aria-hidden />
                Yak is updating
            </span>
            <span className="text-body">New work waits until it is back</span>
            <span className="text-muted" data-testid="update-strip-started">Started {formatAgoLong(update.startedAt, now)}</span>
        </div>
    );
}
