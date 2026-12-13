import { Link } from '@inertiajs/react';
import { ChevronRight, Webhook } from 'lucide-react';

/** The built-in automation: Sentry already starts work. It is set up on the Channels page. */
export function SentryRow({ url }: { url: string }) {
    return (
        <div className="flex items-center gap-3.5 px-3.5 py-2.5" data-testid="automation-sentry">
            <span className="grid size-[30px] shrink-0 place-items-center rounded-lg bg-panel-2 text-muted" aria-hidden="true"><Webhook size={16} /></span>
            <span className="min-w-0 flex-1">
                <span className="flex items-center gap-2 text-[13.5px] font-medium text-body">
                    <span className="truncate">Fix new Sentry issues</span>
                    <span className="shrink-0 rounded-full bg-panel-2 px-2 py-px text-[11.5px] font-normal text-muted">Built in</span>
                </span>
                <span className="block truncate text-[12.5px] text-muted">When Sentry reports a new error</span>
            </span>
            <Link href={url} className="inline-flex shrink-0 items-center gap-1 text-[12.5px] text-accent-text hover:underline" aria-label="Set up Sentry on the Channels page">
                Set up
                <ChevronRight size={13} aria-hidden="true" />
            </Link>
        </div>
    );
}
