import { useState } from 'react';
import { Tooltip, cn } from '@geocodio/console-ui';
import { formatFullTimestamp } from '@/lib/format';

/** A short clock time whose tooltip gives the full date and how long ago it was, measured when the pointer arrives. */
export function Timestamp({ at, className }: { at: string; className?: string }) {
    const [now, setNow] = useState(Date.now);

    return (
        <Tooltip label={formatFullTimestamp(at, now)}>
            <time dateTime={at} className={cn('cursor-default', className)} onPointerEnter={() => setNow(Date.now())} onFocus={() => setNow(Date.now())}>
                {new Date(at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}
            </time>
        </Tooltip>
    );
}
