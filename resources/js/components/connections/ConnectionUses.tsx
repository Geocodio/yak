import { Link } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import { formatAgo, formatFullTimestamp } from '@/lib/format';
import { toolWords } from '@/lib/toolWords';
import type { ConnectionUse } from '@/types/connections';

/** The last calls of a connection: what, who, in which thread. The text of the call is never shown, only the tool and whether it worked. */
export function ConnectionUses({ uses, connectionName }: { uses: ConnectionUse[]; connectionName: string }) {
    if (uses.length === 0) {
        return <p className="py-2 text-[12.5px] text-muted">Yak has not used {connectionName} yet.</p>;
    }

    return (
        <ul aria-label={`Last uses of ${connectionName}`} className="text-[12.5px]">
            {uses.map((use) => (
                <li key={use.id} className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 border-t border-hair py-2 first:border-t-0 sm:grid-cols-[minmax(0,11rem)_minmax(0,9rem)_minmax(0,1fr)_auto]">
                    <span className="truncate font-medium">{toolWords(use.tool)}</span>
                    <span className="truncate text-muted max-sm:col-start-1 max-sm:row-start-2">{use.person ?? 'Automation'}</span>
                    <span className="truncate max-sm:col-start-1 max-sm:row-start-3">
                        {use.threadUrl !== null && use.threadTitle !== null ? <Link href={use.threadUrl} className="text-accent-text underline-offset-2 hover:underline">{use.threadTitle}</Link> : <span className="text-faint">{use.isInThread ? 'In a thread you cannot open' : 'No thread'}</span>}
                    </span>
                    <time dateTime={use.at} title={formatFullTimestamp(use.at)} className="text-right whitespace-nowrap text-faint max-sm:col-start-2 max-sm:row-start-1">{formatAgo(use.at)}</time>
                    {use.isError && (
                        <span className="col-span-full mt-0.5 flex items-start gap-1.5 text-fail">
                            <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                            <span className="min-w-0 wrap-anywhere">{use.error ?? 'It failed.'}</span>
                        </span>
                    )}
                </li>
            ))}
        </ul>
    );
}
