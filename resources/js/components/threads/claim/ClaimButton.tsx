import { cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import { refreshThreadList } from '@/lib/threadStar';
import { claim as claimRoute } from '@/routes/threads';

type Claim = { claim: () => void; isClaiming: boolean; hasFailed: boolean };

/** Makes the person the owner of a thread that nobody owns. When a teammate was faster, the server's answer says who. */
export function useClaimThread(threadId: string): Claim {
    const [state, setState] = useState<'idle' | 'claiming' | 'failed'>('idle');
    const fail = () => {
        setState('failed');

        return false;
    };

    return {
        isClaiming: state === 'claiming',
        hasFailed: state === 'failed',
        claim: () => {
            setState('claiming');
            router.post(claimRoute.url(threadId), {}, {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setState('idle');
                    refreshThreadList();
                },
                onHttpException: fail,
                onNetworkError: fail,
                onCancel: () => setState('idle'),
            });
        },
    };
}

export function ClaimButton({ claim, title, testId, className }: { claim: Claim; title: string; testId: string; className?: string }) {
    return (
        <button
            type="button"
            disabled={claim.isClaiming}
            aria-label={claim.hasFailed ? `Try again to claim ${title}` : `Claim ${title}`}
            title="Become the owner of this thread"
            onClick={claim.claim}
            data-testid={testId}
            className={cn('inline-flex shrink-0 cursor-pointer items-center gap-1 rounded-control border border-hair-strong bg-panel font-medium text-body shadow-card hover:bg-panel-2 disabled:cursor-default disabled:text-muted', className)}
        >
            {claim.isClaiming ? <LoaderCircle size={11} className="animate-spin motion-reduce:animate-none" aria-hidden /> : null}
            {claim.hasFailed ? 'Try again' : 'Claim'}
        </button>
    );
}
