import { StatusPill } from '@geocodio/console-ui';
import { Loader2 } from 'lucide-react';
import type { AccountStatus } from '@/types/claudeAccounts';

/** Healthy is implied, so only a problem, or a key still being checked, gets a badge. */
export function StatusBadge({ status }: { status: AccountStatus }) {
    if (status === 'active') {
        return null;
    }

    if (status === 'checking') {
        return (
            <span className="inline-flex items-center gap-1.5 rounded-pill bg-panel-2 px-2 py-0.5 text-[11.5px] font-medium text-muted" data-testid="account-checking">
                <Loader2 size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />Checking the key…
            </span>
        );
    }

    return status === 'expired' ? <StatusPill tone="warn" label="Expired" /> : <StatusPill tone="fail" label="Needs a new secret" />;
}
