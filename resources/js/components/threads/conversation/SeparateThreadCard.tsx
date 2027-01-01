import { cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { LoaderCircle, MessageSquarePlus } from 'lucide-react';
import { formatCount } from '@/lib/format';
import { show } from '@/routes/threads';
import type { SeparateThreadData } from '@/types/thread-events';

const CHIP = 'rounded-pill border border-hair bg-panel-2 px-2 py-0.5 text-[11px] text-muted';

/** A thread of its own that Yak started from this one. Its work does not come back here, so the card shows no progress. */
export function SeparateThreadCard({ card }: { card: SeparateThreadData }) {
    const { thread, state, files, missing } = card;
    const isStarting = state === 'starting';
    const Icon = isStarting ? LoaderCircle : MessageSquarePlus;

    return (
        <div className="ml-9 rounded-card border border-hair bg-panel px-3 py-2.5 text-[13px] max-sm:ml-0" data-testid="separate-thread-card" data-state={state}>
            <div className="flex flex-wrap items-start gap-2.5">
                <span aria-hidden className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-control bg-panel-2 text-muted">
                    <Icon className={cn('size-4', isStarting && 'animate-spin motion-reduce:animate-none')} />
                </span>
                <div className="min-w-0 flex-1">
                    <p className="text-[12px] text-muted" role="status">{isStarting ? 'Starting a separate thread' : 'Started a separate thread'}</p>
                    <p className="font-medium break-words text-body">{thread === null ? 'Private thread' : thread.title}</p>
                    {thread !== null && (
                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                            {thread.repo !== null && <span className={CHIP}>{thread.repo}</span>}
                            <span className={CHIP}>{thread.visibility === 'private' ? 'Private' : 'Team'}</span>
                            {files > 0 && <span className={CHIP}>{formatCount(files)} {files === 1 ? 'file' : 'files'}</span>}
                        </div>
                    )}
                    {!isStarting && (
                        <p className="mt-1.5 text-[12px] text-muted">
                            {thread?.isWaitingForRepository ? `Begins when the setup of ${thread.repo} is done.` : 'Independent of this thread. Nothing comes back here.'}
                        </p>
                    )}
                </div>
                {!isStarting && thread !== null && (
                    <Link href={show.url(thread.id)} className="inline-flex h-8 shrink-0 items-center rounded-control border border-hair px-3 text-[12.5px] font-medium text-body hover:bg-panel-2 max-sm:h-11 max-sm:w-full max-sm:justify-center" data-testid="separate-thread-open">
                        Open thread
                    </Link>
                )}
            </div>
            {missing.length > 0 && (
                <div className="mt-2 rounded-control bg-warn-soft px-3 py-2 text-[12.5px] text-body" data-testid="separate-thread-missing">
                    <p>{missing.length === 1 ? 'This file did not come along. Add it in the new thread.' : 'These files did not come along. Add them in the new thread.'}</p>
                    <ul className="mt-0.5 break-words">
                        {missing.map((file) => <li key={file}>{file}</li>)}
                    </ul>
                </div>
            )}
        </div>
    );
}
