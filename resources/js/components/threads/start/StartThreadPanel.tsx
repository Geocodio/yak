import { Link, router, usePage } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Loader2, TriangleAlert } from 'lucide-react';
import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { AccountDialog } from '@/components/accounts/AccountDialog';
import { YakMark } from '@/components/brand/YakMark';
import type { StartExample, StartWork } from '@/components/start/StartFieldContext';
import { useDocsUrl } from '@/lib/docsUrl';
import { RepositoryAccessCard } from '@/components/repositoryAccess/RepositoryAccessCard';
import { useRepositoryAccess } from '@/repositoryAccess/useRepositoryAccess';
import { edit as editRepository } from '@/routes/repos';
import { repositorySetup } from '@/routes/threads';
import type { PickedTicket } from '@/types/linear';
import type { ProjectRef } from '@/types/projects';
import type { SharedProps } from '@/types/shared';
import type { NewThreadPageData, RepositorySetupState, SharedFile } from '@/types/threads';
import { NO_REPOSITORY } from './RepositoryPicker';
import type { StartMode } from './startDraft';
import { StartThreadForm } from './StartThreadForm';

type Props = Omit<NewThreadPageData, 'emailToYakAddress'> & {
    /** Closes the dialog, or leaves the page. Without it the "Not now" button is hidden. */
    onDismiss?: () => void;
    /** Props a partial reload fetches after a Claude account is connected. */
    reloadOnly: string[];
    onStarted?: () => void;
    autoFocus?: boolean;
    /** Drops the composer's own card edge, for a host that already draws one. */
    isEmbedded?: boolean;
    /** Shown in a bottom sheet, with a wide Start button pinned to its bottom. */
    isSheet?: boolean;
    /** A request dropped into the composer by an example chip. */
    example?: StartExample;
    /** A pull request picked outside the composer, which the thread continues. */
    startWork?: StartWork;
    /** The Linear ticket the thread starts from, picked outside the composer. */
    pickedTicket?: PickedTicket | null;
    onTicketDrop?: () => void;
    /** Text the description starts with. */
    initialDescription?: string;
    /** The mode the composer opens with; it wins over the saved draft's mode. */
    initialMode?: StartMode;
    /** A pull request the thread continues, picked where the composer opened from. */
    initialPullRequest?: { repo: string; number: number };
    /** The project the composer opened for. */
    initialProject?: ProjectRef;
    /** The repository the composer opened for; it wins over the saved draft's repository. */
    initialRepository?: string;
    /** The description is the text of an idea, which names these files. */
    ideaFiles?: SharedFile[];
};

type SetupSnapshot = { status: RepositorySetupState; step: string | null; failure: string | null };

const POLL_INTERVAL_MS = 3000;

function BlockingState({ testId, title, body, children }: { testId: string; title: string; body: string; children: ReactNode }) {
    return (
        <div className="flex flex-col items-center px-6 py-10 text-center" data-testid={testId}>
            <YakMark className="size-14 drop-shadow-[0_6px_10px_rgba(26,26,31,0.14)]" />
            <h2 className="mt-4 text-[18px] font-semibold tracking-[-0.01em] text-body">{title}</h2>
            <p className="mt-2 max-w-[440px] text-[13.5px] leading-[1.55] text-muted">{body}</p>
            {children}
        </div>
    );
}

function NoAccountState({ onDismiss, onAddAccount }: { onDismiss?: () => void; onAddAccount: () => void }) {
    const docsUrl = useDocsUrl('claude-accounts/');

    return (
        <BlockingState
            testId="new-thread-no-account"
            title="Connect a Claude account"
            body="Threads run on a Claude account. Add your own, and your usage counts against your plan. Or ask an admin to add the shared Yak account."
        >
            <div className="mt-6 flex items-center gap-2">
                <Button variant="primary" onClick={onAddAccount} data-testid="new-thread-add-account">
                    Add your account
                </Button>
                {onDismiss && (
                    <Button variant="secondary" onClick={onDismiss} data-testid="new-thread-not-now">
                        Not now
                    </Button>
                )}
            </div>
            <a href={docsUrl} target="_blank" rel="noreferrer" className="mt-4 text-[12.5px] text-accent-text hover:underline">
                How accounts work
            </a>
        </BlockingState>
    );
}

function SetupStrip({ repo, snapshot }: { repo: string; snapshot: SetupSnapshot }) {
    if (snapshot.status === 'failed') {
        const reason = snapshot.failure !== null ? `${snapshot.failure.charAt(0).toUpperCase()}${snapshot.failure.slice(1)}.` : 'The last setup failed.';

        return (
            <div className="mb-3 flex flex-wrap items-start gap-3 rounded-card bg-warn-soft px-4 py-3" data-testid="new-thread-repo-setup-failed">
                <TriangleAlert size={16} className="mt-0.5 shrink-0 text-warn" aria-hidden="true" />
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] font-medium text-body">Setup needs to run again for {repo}</p>
                    <p className="mt-0.5 text-[12.5px] text-muted" data-testid="new-thread-repo-setup-failure">
                        {reason} Starting the thread queues a fresh setup, and the thread starts once setup has run.
                    </p>
                </div>
                <Link href={editRepository.url(repo)} data-testid="new-thread-open-repository">
                    <Button variant="secondary" tabIndex={-1}>
                        Open repository
                    </Button>
                </Link>
            </div>
        );
    }

    return (
        <div className="mb-3 flex items-start gap-3 rounded-card bg-info-soft px-4 py-3" data-testid="new-thread-repo-setting-up">
            <Loader2 size={16} className="mt-0.5 shrink-0 animate-spin text-info" aria-hidden="true" />
            <div className="min-w-0 flex-1">
                <p className="text-[13px] font-medium text-body">Setting up {repo}</p>
                <p className="mt-0.5 text-[12.5px] text-muted">
                    {snapshot.step !== null ? `${snapshot.step}.` : 'This takes a few minutes, once.'} Your thread starts as soon as it is ready.
                </p>
            </div>
        </div>
    );
}

/**
 * Wraps the start-a-thread form with the states in which a thread cannot
 * start yet (no repository this person can open, no usable Claude account) and the strip of a repository
 * whose setup is running or failed. A thread of such a repository is queued and waits for setup.
 */
export function StartThreadPanel({ onDismiss, reloadOnly, ...data }: Props) {
    const { setup } = usePage<SharedProps>().props;
    const { view } = useRepositoryAccess(data.repos.length > 0, reloadOnly);
    const [isWithoutRepository, setIsWithoutRepository] = useState(false);
    // An idea needs no repository, so the way to get one does not stand before it.
    const initialRepository = view !== null && (isWithoutRepository || data.initialMode === 'idea') ? NO_REPOSITORY : data.initialRepository;
    const [repo, setRepo] = useState(initialRepository ?? data.defaultRepo ?? '');
    const [isAccountDialogOpen, setIsAccountDialogOpen] = useState(false);
    const [liveBySlug, setLiveBySlug] = useState<Record<string, SetupSnapshot>>({});

    const selected = data.repos.find((candidate) => candidate.slug === repo);
    const snapshot: SetupSnapshot | null = selected ? (liveBySlug[selected.slug] ?? { status: selected.setupStatus, step: selected.setupStep, failure: selected.setupFailure }) : null;
    const isSettingUp = snapshot !== null && (snapshot.status === 'pending' || snapshot.status === 'running' || snapshot.status === 'failed');
    const slug = selected?.slug;

    const isPolling = snapshot !== null && (snapshot.status === 'pending' || snapshot.status === 'running');

    useEffect(() => {
        if (!isPolling || slug === undefined) {
            return;
        }
        let stopped = false;
        const poll = async () => {
            try {
                const response = await fetch(repositorySetup.url({ query: { repo: slug } }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (response.ok && !stopped) {
                    const next: SetupSnapshot = await response.json();
                    setLiveBySlug((current) => ({ ...current, [slug]: next }));
                    if (next.status === 'ready' || next.status === 'failed') {
                        return;
                    }
                }
            } catch {
                // A dropped poll is retried on the next tick.
            }
            if (!stopped) {
                timer = window.setTimeout(poll, POLL_INTERVAL_MS);
            }
        };
        let timer = window.setTimeout(poll, POLL_INTERVAL_MS);

        return () => {
            stopped = true;
            window.clearTimeout(timer);
        };
    }, [isPolling, slug]);

    const closeAccountDialog = useCallback(() => {
        setIsAccountDialogOpen(false);
        router.reload({ only: [...reloadOnly, 'setup'] });
    }, [reloadOnly]);

    if (view !== null && initialRepository !== NO_REPOSITORY) {
        return <RepositoryAccessCard view={view} onStartWithoutRepository={() => setIsWithoutRepository(true)} onDismiss={onDismiss} className={data.isEmbedded === true ? 'border-0 shadow-none' : undefined} />;
    }

    if (data.picker.accounts.every((account) => account.usable === false)) {
        return (
            <>
                <NoAccountState onDismiss={onDismiss} onAddAccount={() => setIsAccountDialogOpen(true)} />
                {isAccountDialogOpen && setup !== null && <AccountDialog mode="add" models={setup.models} hasDefault={setup.hasOwnAccount} onClose={closeAccountDialog} />}
            </>
        );
    }

    return (
        <>
            {snapshot !== null && selected !== undefined && isSettingUp && <SetupStrip repo={selected.slug} snapshot={snapshot} />}
            <StartThreadForm {...data} initialRepository={initialRepository} onRepoChange={setRepo} isQueueing={isSettingUp} />
        </>
    );
}
