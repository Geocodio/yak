import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { formatAgo } from '@/lib/format';
import { show } from '@/routes/threads';
import type { AutomationRunMark } from '@/types/automations';

/** The last thing an automation found, with the way to its thread. */
export function FoundCard({ found, children }: { found: AutomationRunMark; children?: ReactNode }) {
    return (
        <div className="min-w-0 self-start rounded-xl border border-hair-strong bg-panel p-3.5" data-testid="automation-found">
            <h4 className="text-[13.5px] font-semibold text-body wrap-anywhere">{found.headline ?? 'It found something'}</h4>
            <p className="mt-0.5 text-[12.5px] text-muted">{formatAgo(found.at)}</p>
            {children}
            {found.threadId !== null && (
                <Link href={show.url(found.threadId)} className="mt-3 inline-flex h-8 items-center rounded-lg bg-accent px-3 text-[13px] font-medium text-accent-ink hover:brightness-[1.07]">
                    Open the thread
                </Link>
            )}
        </div>
    );
}
