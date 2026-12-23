import { IconButton } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { CheckCircle2, CircleAlert, Loader2, RefreshCw, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { redirect as linearRedirect } from '@/routes/auth/linear';
import { connect as githubConnect } from '@/routes/settings/github';
import type { ActionRun } from '@/types/async';
import type { SharedProps } from '@/types/shared';
import { PAGES_WITH_ACCESS_CARD } from '@/components/setup/accessCardPages';
import { STILL_WORKING_AFTER_MS } from './asyncState';
import { useLiveProps } from './useLiveProps';

const SHOW_FINISHED_FOR_MS = 10 * 60_000;
const SHOWN_DONE_KEY = 'yak.connectBanners.shownDone';

function shownDoneRuns(): number[] {
    try {
        const stored: unknown = JSON.parse(window.localStorage.getItem(SHOWN_DONE_KEY) ?? '[]');

        return Array.isArray(stored) ? stored.filter((value): value is number => typeof value === 'number') : [];
    } catch {
        return [];
    }
}

function rememberShownDone(runId: number): void {
    try {
        window.localStorage.setItem(SHOWN_DONE_KEY, JSON.stringify([...shownDoneRuns().filter((id) => id !== runId), runId].slice(-20)));
    } catch {
        // The banner then shows again on the next full page load, which is acceptable.
    }
}

type Provider = {
    kind: string;
    name: string;
    pendingDetail: string;
    connectUrl: () => string;
    connectedDetail: (run: ActionRun) => string;
};

/** What connecting opened up; a person who sees none gets the reason from the page itself. */
function repositoryCount(count: unknown): string {
    return typeof count !== 'number' || count === 0 ? '.' : `, and ${count === 1 ? 'your repository is' : `your ${count} repositories are`} ready.`;
}

const PROVIDERS: Provider[] = [
    {
        kind: 'github.connect',
        name: 'GitHub',
        pendingDetail: 'Reading your account and its SSH keys',
        connectUrl: () => githubConnect.url({ query: { return: window.location.pathname + window.location.search } }),
        connectedDetail: (run) => (typeof run.result?.login === 'string' ? `You are ${run.result.login} there${repositoryCount(run.result.repositories)}` : 'Your account is linked'),
    },
    {
        kind: 'linear.connect',
        name: 'Linear',
        pendingDetail: 'Reading your workspace',
        connectUrl: () => linearRedirect.url(),
        connectedDetail: (run) => (typeof run.result?.workspaceName === 'string' ? `Workspace ${run.result.workspaceName}` : 'The workspace is linked'),
    },
];

function Banner({ provider, run }: { provider: Provider; run: ActionRun }) {
    const { url } = usePage();
    const [mountedOnUrl] = useState(url);
    const [wasShownBefore] = useState(() => run.status === 'done' && shownDoneRuns().includes(run.id));
    const [isDismissed, setIsDismissed] = useState(false);

    useEffect(() => {
        if (run.status === 'done') {
            rememberShownDone(run.id);
        }
    }, [run.status, run.id]);

    if (run.status === 'pending') {
        const isLong = Date.now() - new Date(run.startedAt).getTime() >= STILL_WORKING_AFTER_MS;

        return (
            <div role="status" data-testid={`connect-${provider.kind}`} className="mx-4 mt-3 flex items-start gap-3 rounded-card border border-hair bg-panel-2 px-4 py-3 sm:mx-8">
                <Loader2 size={16} className="mt-0.5 shrink-0 animate-spin text-muted motion-reduce:animate-none" aria-hidden="true" />
                <div className="min-w-0 flex-1">
                    <div className="text-[13.5px] font-medium">Connecting {provider.name}…</div>
                    <div className="text-[12px] text-muted">{run.message ?? provider.pendingDetail}{isLong ? '. Still working' : ''}</div>
                </div>
            </div>
        );
    }

    const isRecent = run.finishedAt !== null && Date.now() - new Date(run.finishedAt).getTime() < SHOW_FINISHED_FOR_MS;

    if (isDismissed || !isRecent) {
        return null;
    }

    if (run.status === 'done') {
        // "Connected" is said once, on the page the person came back to; the next page or load drops it.
        if (wasShownBefore || url !== mountedOnUrl) {
            return null;
        }

        return (
            <div role="status" data-testid={`connect-${provider.kind}`} className="mx-4 mt-3 flex items-start gap-3 rounded-card border border-hair bg-ok-soft px-4 py-3 sm:mx-8">
                <CheckCircle2 size={16} className="mt-0.5 shrink-0 text-ok" aria-hidden="true" />
                <div className="min-w-0 flex-1">
                    <div className="text-[13.5px] font-medium">{provider.name} connected</div>
                    <div className="text-[12px] text-muted">{provider.connectedDetail(run)}</div>
                </div>
                <IconButton label="Dismiss" onClick={() => setIsDismissed(true)}><X size={14} aria-hidden="true" /></IconButton>
            </div>
        );
    }

    return (
        <div role="alert" data-testid={`connect-${provider.kind}`} className="mx-4 mt-3 flex items-start gap-3 rounded-card border border-hair bg-fail-soft px-4 py-3 sm:mx-8">
            <CircleAlert size={16} className="mt-0.5 shrink-0 text-fail" aria-hidden="true" />
            <div className="min-w-0 flex-1 space-y-1">
                <div className="text-[13.5px] font-semibold text-fail">Could not connect {provider.name}</div>
                {run.message && <div className="text-[12.5px]">{run.message}</div>}
                <button type="button" onClick={() => window.location.assign(provider.connectUrl())} className="inline-flex cursor-pointer items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-2.5 py-1 text-[12.5px] font-medium hover:bg-panel-2">
                    <RefreshCw size={12} aria-hidden="true" />Try again
                </button>
            </div>
            <IconButton label="Dismiss" onClick={() => setIsDismissed(true)}><X size={14} aria-hidden="true" /></IconButton>
        </div>
    );
}

/**
 * Where a GitHub or Linear connect stands after the person comes back from the provider: the job exchanges the
 * code, so every page can show "Connecting…", the result, or the reason with Try again.
 */
export function ConnectAccountBanners() {
    const { userActionRuns, auth, setup } = usePage<SharedProps>().props;
    const { component } = usePage();
    // The card on these pages shows how the connect goes, up to the moment it is done.
    const isSaidByCard = PAGES_WITH_ACCESS_CARD.includes(component) && setup?.hasLinkedGitHub !== true;
    const runs = userActionRuns ?? undefined;
    const hasConnectRun = runs !== undefined && PROVIDERS.some((provider) => runs[provider.kind] !== undefined);
    const pendingRunIds = PROVIDERS.map((provider) => runs?.[provider.kind]).filter((run) => run?.status === 'pending').map((run) => run?.id).join(',');
    const previousPendingRunIds = useRef(pendingRunIds);

    // A finished connect changes more than the run: the setup bar, the profile card and co-owner panels read the link too.
    useEffect(() => {
        const finished = previousPendingRunIds.current.split(',').filter((id) => id !== '' && !pendingRunIds.split(',').includes(id));
        previousPendingRunIds.current = pendingRunIds;

        if (finished.length > 0) {
            router.reload();
        }
    }, [pendingRunIds]);

    // Only a page that just came back from a provider listens; every other page stays off the channel.
    useLiveProps({
        channel: hasConnectRun && auth.user ? `user.${auth.user.id}` : null,
        props: ['userActionRuns'],
        isWaiting: hasConnectRun && PROVIDERS.some((provider) => runs?.[provider.kind]?.status === 'pending'),
    });

    if (runs === undefined) {
        return null;
    }

    return (
        <>
            {PROVIDERS.filter((provider) => !(provider.kind === 'github.connect' && isSaidByCard)).map((provider) => (runs[provider.kind] ? <Banner key={`${provider.kind}-${runs[provider.kind].id}`} provider={provider} run={runs[provider.kind]} /> : null))}
        </>
    );
}
