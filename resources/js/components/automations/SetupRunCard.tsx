import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { TriangleAlert } from 'lucide-react';
import { formatAgo } from '@/lib/format';
import { show as showThread } from '@/routes/threads';
import type { SetupRun } from '@/types/automations';
import { DrawingBoard } from './DrawingBoard';

const LINK = 'inline-flex h-8 shrink-0 items-center rounded-lg border border-hair-strong bg-panel px-3 text-[13px] font-medium text-body transition-colors duration-150 hover:bg-panel-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)] motion-reduce:transition-none';

/** The setup runs that have not drawn an automation yet: drawing it, waiting for a sandbox, or stopped before it finished. */
export function SetupRunCard({ run }: { run: SetupRun }) {
    const href = showThread.url(run.threadId);

    if (run.state === 'failed') {
        return (
            <div className="row-enter flex flex-wrap items-start gap-3 rounded-xl border border-hair-strong bg-panel p-3.5 shadow-card" role="alert" data-testid="setup-run" data-state="failed">
                <span className="grid size-[30px] shrink-0 place-items-center rounded-lg bg-fail-soft text-fail" aria-hidden="true"><TriangleAlert size={16} /></span>
                <div className="min-w-0 flex-1">
                    <h3 className="text-[14px] font-semibold text-body">Setup could not finish</h3>
                    <p className="mt-0.5 text-[13px] text-muted">The run stopped before it drew an automation, {formatAgo(run.startedAt)}. Open its thread to see where it stopped, or describe it again above.</p>
                </div>
                <Link href={href} className={cn(LINK, 'max-sm:ml-[42px]')}>Open the thread</Link>
            </div>
        );
    }

    const isWaiting = run.state === 'waiting';

    return (
        <div className="row-enter overflow-hidden rounded-xl border border-hair-strong bg-panel shadow-card" role="status" data-testid="setup-run" data-state={run.state}>
            <div className="flex flex-wrap items-center gap-3 px-3.5 py-3">
                {isWaiting
                    ? (
                        <span className="flex h-[30px] w-[30px] shrink-0 items-end justify-center gap-[2px] pb-1.5" aria-hidden="true">
                            {[0, 1, 2, 3].map((index) => <i key={index} className={cn('block w-[3px] rounded-[1px]', index < 3 ? 'h-3 bg-hair-strong' : 'h-4 animate-pulse bg-accent motion-reduce:animate-none')} />)}
                        </span>
                    )
                    : <span className="grid size-[30px] shrink-0 place-items-center" aria-hidden="true"><i className="block size-2.5 animate-pulse rounded-full bg-accent motion-reduce:animate-none" /></span>}
                <div className="min-w-0 flex-1">
                    <h3 className="text-[14px] font-semibold text-body">{isWaiting ? 'Waiting for a sandbox' : 'Drawing your automation'}</h3>
                    <p className="mt-0.5 text-[13px] text-muted wrap-anywhere">
                        {isWaiting ? 'Starts when a sandbox frees up. People\u2019s threads go first, so it can take a few minutes.' : (run.step ?? 'Reading your repositories and what already runs in them.')}
                        <span className="text-faint"> Started {formatAgo(run.startedAt)}.</span>
                    </p>
                </div>
                <Link href={href} className={cn(LINK, 'max-sm:ml-[42px]')}>Watch it work</Link>
            </div>
            {!isWaiting && <div className="border-t border-hair bg-panel-2/40 px-4 py-4"><DrawingBoard isDrawing className="max-w-[360px]" /></div>}
        </div>
    );
}
